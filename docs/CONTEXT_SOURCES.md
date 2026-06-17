# Context Sources

Outward-pointing index of source material that has shaped this project. See `MEMORY.md` for inward-pointing state/preferences.

## Problem framing & design

- **Slack — "managed queues question" thread** · https://laravel.slack.com/archives/C09B5E8T1C4/p1781624711252149 · 2026-06-16 · A private-cloud lead asked whether an external EventBridge rule can target a Laravel Cloud Managed Queue and whether a custom pop-time queue driver (their `eventbridge-sqs` driver) is supported. Kieran confirmed Managed Queues **must** use the Cloud queue driver (no custom drivers), so the raw-EventBridge→Laravel-job transform has to happen *before* SQS — via an EventBridge pipe or a Lambda. This is the origin/justification for the whole Lambda approach.

## Writeups

- **Notion — "EventBridge → Managed Queues: PHP Lambda Transformer"** · https://app.notion.com/p/3823f372b48080619eece9d2d96a54ac · 2026-06-17 · Solutions Engineering writeup (Go-to-Market space) of this field hack: problem statement, architecture, Bref setup, deployment, IAM + `SQS_QUEUE_URL` config. Generated from the Obsidian note below + the Slack thread above.
- **Obsidian note — "using bref and a custom php runtime for lambda to transform eventbridge events…"** · local vault · 2026-06-17 · Original scratch notes for the setup/deploy/config steps; source for the Notion writeup. Screenshots (IAM, env var, received SQS messages) live only in the vault.
