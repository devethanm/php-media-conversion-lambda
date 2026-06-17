<?php

/*
|--------------------------------------------------------------------------
| EventBridge -> Laravel job -> SQS (Bref custom runtime)
|--------------------------------------------------------------------------
|
| EventBridge invokes this Lambda directly with a raw "MediaConvert Job
| State Change" event. We rewrite that event into a payload that looks
| exactly like a job dispatched by our Laravel backend, then push it onto
| an SQS queue so the regular Laravel queue worker can consume it with the
| stock `sqs` driver (no custom queue class required on the Laravel side).
|
| Wiring (EventBridge rule, IAM, env vars) is handled elsewhere. This file
| only needs the queue URL via the SQS_QUEUE_URL environment variable and
| `sqs:SendMessage` permission on the Lambda's execution role.
|
*/

namespace Modules\MediaConversion\Jobs {
    /**
     * A minimal stand-in for the real Laravel job. We never *run* it here — we
     * only need an object that serializes to the exact same string Laravel
     * produces, so the worker can unserialize it on the other side.
     *
     * The property list and ordering mirror the Queueable trait followed by
     * AbstractEventBridgeJob's own `$detail` / `$payload`, which is what ends
     * up in the serialized `command` string.
     */
    class UpdateMediaConversionStatusJob
    {
        public $job = null;
        public $connection = null;
        public $queue = null;
        public $delay = null;
        public $afterCommit = null;
        public $middleware = [];
        public $chained = [];
        public $chainConnection = null;
        public $chainQueue = null;
        public $chainCatchCallbacks = null;
        public $detail = [];
        public $payload = [];

        /**
         * @param array $detail  The `detail` section of the EventBridge event.
         * @param array $payload The full EventBridge event.
         */
        public function __construct(array $detail, array $payload)
        {
            $this->detail = $detail;
            $this->payload = $payload;
        }
    }
}

namespace {
    require __DIR__ . '/vendor/autoload.php';

    use Aws\Sqs\SqsClient;
    use Modules\MediaConversion\Jobs\UpdateMediaConversionStatusJob;

    /**
     * Maps an EventBridge "source::detail-type" to the Laravel job class that
     * should handle it. (Replaces the config-driven lookup in the original.)
     */
    const EVENTBRIDGE_JOB_DEFINITIONS = [
        'aws.mediaconvert::MediaConvert Job State Change' => UpdateMediaConversionStatusJob::class,
    ];

    /**
     * Pull the EventBridge event out of the Lambda input.
     *
     * Direct EventBridge invocation hands us the event as-is. We also tolerate
     * the SQS-record shape (`{"Body": "<json>"}`) so the function stays easy to
     * exercise from saved SQS samples / local tests.
     */
    function extractEventBridgePayload(array $event): array
    {
        if (isset($event['Body']) && is_string($event['Body'])) {
            return json_decode($event['Body'], true) ?: [];
        }

        return $event;
    }

    /**
     * Resolve the job class for an EventBridge payload, or null if none maps.
     */
    function resolveEventBridgeJobClass(array $payload): ?string
    {
        $eventKey = ($payload['source'] ?? '') . '::' . ($payload['detail-type'] ?? '');

        return EVENTBRIDGE_JOB_DEFINITIONS[$eventKey] ?? null;
    }

    /**
     * Generate a RFC 4122 v4 UUID (what Laravel's Str::uuid() puts on the job).
     */
    function generateUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40); // version 4
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80); // variant 10xx

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Build the Laravel queue payload for an EventBridge event, or null when no
     * job is mapped for the event type.
     *
     * Mirrors Illuminate\Queue\Queue::createObjectPayload(). The trailing
     * `tenantId` is the value our multi-tenant createPayloadUsing() hook
     * appends to every job payload.
     */
    function buildLaravelJobPayload(array $payload): ?array
    {
        $jobClass = resolveEventBridgeJobClass($payload);

        if ($jobClass === null) {
            return null;
        }

        $detail = $payload['detail'] ?? [];

        // Serialize the job exactly as Laravel would (serialize(clone $job)).
        $job = new $jobClass($detail, $payload);

        return [
            'uuid' => generateUuid(),
            'displayName' => $jobClass,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => null,
            'maxExceptions' => null,
            'failOnTimeout' => false,
            'backoff' => null,
            'timeout' => null,
            'retryUntil' => null,
            'data' => [
                'commandName' => $jobClass,
                'command' => serialize($job),
            ],
            'tenantId' => $detail['userMetadata']['tenantId'] ?? null,
        ];
    }

    /**
     * Push the encoded job payload onto SQS. Returns the SQS MessageId, or null
     * when no queue is configured (we log a friendly note and skip).
     */
    function sendToSqs(string $messageBody): ?string
    {
        $queueUrl = getenv('SQS_QUEUE_URL') ?: null;

        if ($queueUrl === null) {
            error_log('SQS_QUEUE_URL env variable not set, skipping sending the message to SQS.');

            return null;
        }

        $sqs = new SqsClient([
            'region' => getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
            'version' => 'latest',
            // Credentials come from the Lambda execution role automatically.
        ]);

        $result = $sqs->sendMessage([
            'QueueUrl' => $queueUrl,
            'MessageBody' => $messageBody,
        ]);

        return $result['MessageId'] ?? null;
    }

    return function ($event) {
        $payload = extractEventBridgePayload((array) $event);

        $jobPayload = buildLaravelJobPayload($payload);

        // No job mapped for this event type — nothing to enqueue.
        if ($jobPayload === null) {
            error_log(sprintf(
                'No job mapped for EventBridge event "%s::%s", skipping.',
                $payload['source'] ?? '',
                $payload['detail-type'] ?? ''
            ));

            return ['status' => 'skipped', 'reason' => 'no_job_mapped'];
        }

        // Laravel encodes job payloads with JSON_UNESCAPED_UNICODE only.
        $messageBody = json_encode($jobPayload, JSON_UNESCAPED_UNICODE);

        $messageId = sendToSqs($messageBody);

        return [
            'status' => $messageId === null ? 'transformed_not_sent' : 'sent',
            'messageId' => $messageId,
            'uuid' => $jobPayload['uuid'],
        ];
    };
}
