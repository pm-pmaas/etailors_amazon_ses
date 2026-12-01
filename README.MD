# Mautic AWS SES Plugin with SNS Callback

This plugin provides integration between [Mautic 5, 6 and 7](https://www.mautic.org) and [Amazon SES](https://aws.amazon.com/ses/) for sending emails through AWS. It also integrates with [Amazon SNS](https://aws.amazon.com/sns/) for handling email feedback such as bounces and complaints via callbacks. (PHP >= 8.1 required; Note: Mautic 7 itself requires PHP 8.2)

This is a custom plugin inspired by the structure of:
- [mabumusa1/ses-plugin](https://github.com/mabumusa1/ses-plugin)
- [ts-navghane/sparkpost-plugin](https://github.com/ts-navghane/sparkpost-plugin)

Feel free to suggest improvements or provide feedback — this is my first Mautic plugin and community contributions are welcome.

---

## Features
- Send emails through Amazon SES using the API.
- Support for setting AWS regions and optional custom rate limits in the DSN.
- Integration with Amazon SNS to process bounces and complaints via callback.
- Built-in **rate limiting** to honor SES sending quotas.
- Dynamic **batch size** matching the current SES max send rate.
- Auto-fetch and cache your SES sending quota.
- Manual override of rate limit with `ratelimit` DSN option.
- Configurable AWS SES HTTP timeouts with `connect_timeout` and `timeout` DSN options.
- Configurable retries with `inline_retries` and `sdk_max_attempts` DSN options.
- Optional retry handling for partial email failures.

---

## Installation

### 1. Download and Install the Plugin

#### Install manual

1. Download or clone the repository to your Mautic plugins directory:

   ```bash
   cd /path/to/your/mautic/plugins
   git clone https://github.com/yourusername/mautic-aws-ses-plugin.git AmazonSesBundle
   ```

2. Clear Mautic’s cache:
   
   ```bash
   php /path/to/mautic/bin/console cache:clear
   ```

3. Go to **Mautic Settings > Plugins** and click the “Install/Update Plugins” button.

---

#### Install via Composer

If you prefer installing via Composer, run the following command from your Mautic root directory:

```bash
composer require etailors/mautic-amazon-ses:^1.0 -W 
```
Version number 

Then clear the cache and reload the plugins:

```bash
rm -rf var/cache/*
php bin/console mautic:plugins:reload
```

> **Note:**  
> The plugin will automatically install into `plugins/AmazonSesBundle`.

---

### 2. Configure Amazon SES Settings

1. In Mautic, navigate to **Settings > Email Settings**.
2. Select the newly installed **AWS SES** option.
3. In the **DSN** field, enter your connection string in the following format:

   ```text
   mautic+ses+api://<AWS_ACCESS_KEY>:<AWS_SECRET_KEY>@default?region=<AWS_REGION>&ratelimit=14&connect_timeout=5&timeout=60&sns_topic_arn=<SNS_TOPIC_ARN>
   ```

   - Replace `<AWS_ACCESS_KEY>` and `<AWS_SECRET_KEY>` with your AWS credentials.
   - Replace `<AWS_REGION>` with your AWS region (e.g., `us-east-1`).
   - Optionally set `ratelimit` to override the SES max send rate manually.
   - Optionally set `connect_timeout` to override the maximum time in seconds to connect to AWS SES. Default: `5`.
   - Optionally set `timeout` to override the maximum total time in seconds for an AWS SES HTTP request. Default: `60`.
   - Optionally set `inline_retries` to the number of inline retries of a send after a transient error
     (a whole number from `0` to `10`). Default: `3`. See [Retry Handling](#retry-handling).
   - Optionally set `sdk_max_attempts` to the number of AWS SDK attempts per SES call (a whole number
     from `1` to `10`). Default: not set, so the AWS SDK default applies (`3`, or `AWS_MAX_ATTEMPTS`
     when `AWS_RETRY_MODE` is also set). When set, the plugin uses the SDK `legacy` retry mode and ignores
     `AWS_MAX_ATTEMPTS` and `AWS_RETRY_MODE`.
   - Set `sns_topic_arn` to the exact SNS topic ARN used for feedback. The callback
     fails closed when no allowed topic is configured. For multiple topics, set
     `amazon_ses_sns_topic_arns` as an array in Mautic's local configuration.

4. Set the region in the `options` parameter, for example:

   ```text
   Label: region   Value: eu-west-1
   ```

![Amazon SES Integration](https://github.com/pm-pmaas/etailors_amazon_ses/blob/1.0.1/Assets/img/mautic-ses-dsn.png)

---

### 3. AWS SES Configuration

1. Ensure that you have verified your domain and email addresses in AWS SES.
2. Set up the appropriate IAM user with permissions to send emails via SES.  
   **Please make sure you create a new IAM user directly via IAM instead of upgrading an SMTP user with the permission: sending via SES API.**

   There are known issues when upgrading SMTP-only users — see: [issue #28](https://github.com/pm-pmaas/etailors_amazon_ses/issues/28).

Your IAM user must have permission to send and get account limits. Here’s an example policy:

```json
{
  "Version": "2012-10-17",
  "Statement": [
    {
      "Sid": "AllowSesSendingAndQuota",
      "Effect": "Allow",
      "Action": [
        "ses:SendEmail",
        "ses:SendRawEmail",
        "ses:GetSendQuota"
      ],
      "Resource": [
        "arn:aws:ses:<region>:<account id>:identity/*",
        "arn:aws:ses:<region>:<account id>:configuration-set/*"
      ]
    }
  ]
}
```

---

### 4. Available Regions

```
af-south-1
ap-northeast-1
ap-northeast-2
ap-south-1
ap-southeast-1
ap-southeast-2
ca-central-1
eu-central-1
eu-north-1
eu-west-1
eu-west-2
eu-west-3
sa-east-1
us-east-1
us-east-2
us-gov-west-1
us-west-1
us-west-2
```

---

## SNS Callback Configuration

To receive feedback from Amazon SES regarding bounces and complaints, you need to set up Amazon SNS.

1. Go to your [Amazon SNS Dashboard](https://console.aws.amazon.com/sns/v3/home).
2. Create a new **Topic** (or use an existing one) for SES feedback.
3. Subscribe to this topic with an **HTTPS endpoint** using the following URL:

   ```text
   https://<your-mautic-instance-url>/mailer/callback
   ```

4. Ensure your topic sends notifications for bounces, complaints, and delivery status.
5. Ensure the exact topic ARN is configured as `sns_topic_arn` in the mailer DSN.
   The plugin verifies the AWS signature and topic before processing any callback.
6. For classic identity-based SNS notifications, enable **Include original headers** for bounce and complaint notifications on the verified SES identity. Mautic uses the `X-EMAIL-ID` header to attribute feedback to the email statistics. Configuration-set event publishing can use the `X-EMAIL-ID` message tag added by this plugin instead.
7. Test your callback configuration by sending test emails and reviewing Mautic logs to verify feedback is processed correctly.

---

## Batch Limit & Throttling

To avoid exceeding SES rate limits, this plugin automatically:

- Caches the current `maxSendRate` returned by AWS SES.
- Dynamically adjusts the batch size to match that rate.
- Throttles outgoing email API calls using `usleep()`.
- Allows overriding the send rate via `ratelimit` DSN option.

This prevents common errors like `TooManyRequests` while maximizing throughput.

---

## Retry Handling

A failed send is retried inline up to `inline_retries` times (default 3). The waits
between retries double: 1 s, 2 s, 4 s, and so on. Only transient errors are retried:

- no answer from SES (connection error or timeout),
- HTTP 5xx,
- throttling (HTTP 429, `TooManyRequestsException`, `ThrottlingException`,
  `LimitExceededException`) and, while AWS SDK retries are enabled, other errors
  the SDK treats as retryable.

Other errors are not retried inline, for example `MessageRejected`,
`BadRequestException`, `MailFromDomainNotVerifiedException`,
`AccountSuspendedException`, `SendingPausedException` or `NotFoundException`.

If some sends of a batch fail, the failed recipients are logged and the batch
counts as sent. If all sends fail, the transport throws, and Mautic's queue
(Symfony Messenger) may retry the whole message with its own retry strategy.

### Worst Case

Each inline attempt is one AWS SDK call, and the SDK makes up to `sdk_max_attempts`
attempts per call. When SES does not answer, one send makes at most:

```text
calls = sdk_max_attempts x (inline_retries + 1)
```

Each attempt can take up to `timeout` seconds, plus the inline waits and the short
SDK waits between attempts.

| DSN options | Calls | Time with `timeout=60` |
| --- | --- | --- |
| defaults (`sdk_max_attempts` not set = 3, `inline_retries=3`) | 12 | about 12 minutes |
| `sdk_max_attempts=1` | 4 | about 4 minutes |
| `sdk_max_attempts=2&inline_retries=1` | 4 | about 4 minutes |
| `sdk_max_attempts=1&inline_retries=0` | 1 | about 1 minute |

---

## Debugging

- To troubleshoot email sending or SNS callback issues, check Mautic’s logs:

  ```
  /path/to/mautic/var/logs
  ```

- You can also monitor SES and SNS performance in **Amazon CloudWatch**.

- When a send fails, the thrown `TransportException` keeps the original error as
  as `previous`. When all sends of a batch fail, the exception has the error of the
  last failed send as its direct `previous`. The message tells the two cases apart:
  - SES answered with an error: `SES answered with HTTP <status> <AWS error code>: <message>`.
  - No answer arrived: `no answer from SES (connection error or timeout): <message>`.

---

## Contributions & Feedback

This is my first Mautic plugin, so I’m open to any feedback or improvements.  
Feel free to open an issue or submit a pull request if you find a bug or have a feature request!

---

## License

This project is licensed under the MIT License — see the [LICENSE](LICENSE) file for details.

---

## Changelog

See [CHANGELOG.md](CHANGELOG.md) for release notes. Version 1.0.31 maintains compatibility with PHP 8.1 for Mautic 6 users, while supporting Mautic 7 (which requires PHP 8.2).
