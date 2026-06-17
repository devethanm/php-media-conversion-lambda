# EventBridge → Managed Queues: PHP Lambda Transformer

A small [Bref](https://bref.sh) PHP Lambda that converts raw AWS EventBridge
events into native Laravel job payloads and pushes them onto an SQS queue.

## Why

Laravel Cloud Managed Queues must use the Cloud queue driver — custom queue
drivers aren't supported. So a pop-time transformation (the usual way an
`eventbridge-sqs` driver turns raw EventBridge messages into Laravel jobs) can't
run on a Managed Queue.

This Lambda moves the transformation **upstream** instead: it rewrites each
EventBridge event into a payload that's byte-for-byte what Laravel itself would
push, then calls `SendMessage` on the target SQS queue. The message enters SQS
already shaped like a Laravel job, so the stock Cloud driver consumes it with no
customization.

> ⚠️ This is an unofficial workaround, not a supported Laravel Cloud feature.

## How it works

```mermaid
flowchart LR
    A["AWS MediaConvert"] --> B["EventBridge rule"]
    B --> C["Bref PHP Lambda<br>(transform)"]
    C -->|SendMessage| D["SQS — Managed Queue"]
    D --> E["Laravel worker<br>(stock Cloud driver)"]
```

EventBridge invokes the Lambda directly with a raw event. The handler
(`media-conversion-handler.php`) rebuilds it into the exact structure Laravel's
queue produces — a generated `uuid`, the `Illuminate\Queue\CallQueuedHandler@call`
job, and the serialized job object in `data.command` — then sends that JSON as
the SQS message body.

### Event mapping

EventBridge events are mapped to a Laravel job class by `source::detail-type`.
The mapping lives in `EVENTBRIDGE_JOB_DEFINITIONS` in the handler:

```php
const EVENTBRIDGE_JOB_DEFINITIONS = [
    'aws.mediaconvert::MediaConvert Job State Change' => UpdateMediaConversionStatusJob::class,
];
```

Events with no mapping are skipped (logged, not enqueued). Add new event types
by extending this map and defining a matching job stand-in class whose property
list and ordering mirror the real Laravel job, so it serializes identically.

## Requirements

- PHP 8.4 (the Lambda runs on Bref's `php-84` function runtime)
- [Composer](https://getcomposer.org)
- Node.js (for the Serverless CLI)
- AWS credentials with permission to deploy the function

## Setup

1. Install PHP dependencies:

   ```bash
   composer install
   ```

   The project requires `bref/bref ^3.0` and `aws/aws-sdk-php ^3.385`.

2. Install an open-source build of the Serverless CLI (free, no Bref Cloud
   account required):

   ```bash
   npm install -g osls
   ```

The deployment is described in `serverless.yml`, which declares the Bref plugin,
the `php-84` runtime, and `media-conversion-handler.php` as the handler.

## Deployment

```bash
serverless deploy
```

SSO profiles aren't reliably picked up by the Serverless CLI. When you need to
pass an explicit region/profile, export credentials first:

```bash
aws sso login --profile {profile-name}
export $(aws configure export-credentials --profile {profile-name} --format env)
serverless deploy --region=us-east-1
```

## Configuration

Three things must be wired up around the function:

1. **SQS queue access policy** — allow the Lambda's execution role to send
   messages to the target queue:

   ```json
   {
     "Effect": "Allow",
     "Principal": { "AWS": "<lambda-execution-role-arn>" },
     "Action": "sqs:SendMessage",
     "Resource": "<target-queue-arn>"
   }
   ```

2. **Lambda execution role** — grant `sqs:SendMessage` on the target queue.

3. **Environment variable** — set `SQS_QUEUE_URL` on the Lambda to the target
   queue's URL. If it's unset, the handler transforms the event but logs and
   skips the send.

AWS credentials are taken from the Lambda execution role automatically, and the
region is read from `AWS_REGION` / `AWS_DEFAULT_REGION` (falling back to
`us-east-1`).
