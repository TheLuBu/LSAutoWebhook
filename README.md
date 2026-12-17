# AutoWebhook for LimeSurvey 6 and 7

Send a webhook to n8n or another HTTP endpoint when a participant submits a LimeSurvey response. Choose which surveys send data, which fields to include and whether to calculate an assessment score.

[Download the plugin ZIP](https://github.com/TheLuBu/LSAutoWebhook/releases/latest) · [Release notes](CHANGELOG.md) · [Report an issue](https://github.com/TheLuBu/LSAutoWebhook/issues)

## Installation

Download the **AutoWebhook** ZIP attached to the release. In LimeSurvey, open the plugin manager and upload the ZIP. For manual installation, extract the archive so that `upload/plugins/AutoWebhook/config.xml` and `AutoWebhook.php` are in the same folder. The repository name is LSAutoWebhook. The plugin directory must be named `AutoWebhook`.

For an upgrade, follow the steps below before activating the plugin.

## Upgrading from 1.x

The plugin keeps the name `AutoWebhook` and the existing global and survey settings. Use PHP 8.3 or 8.4 with cURL. Leave an existing plugin registered during an upgrade. Uninstalling it may erase settings.

1. Back up the database, uploads and application files, including `application/config/security.php`. Restore a copy in an isolated environment with outgoing mail, production webhooks and other external integrations blocked.
2. On that copy, replace the contents of the existing `upload/plugins/AutoWebhook/` directory with the files in the ZIP's `AutoWebhook/` folder. Keep only one plugin directory. For a fresh install use the plugin manager or place the folder in `upload/plugins/`.
3. Activate the plugin in the plugin manager and verify the effective settings for each survey. Existing installations with no saved survey toggle inherit the 1.x behavior of sending to the global URL. Save an explicit choice on each survey.
4. Use synthetic responses with a separate test receiver. Check the HTTP method, the header name, the mapped answer keys and the score before and after the database migration. A preview without a saved response does not trigger a webhook.

### Response mapping and behavior changes

The envelope uses the same keys as 1.6. For saved responses, the plugin reads the native response model once and maps the field names using the survey field map in the response language.

- Question codes remain the keys. Subquestions use `CODE_SUBCODE`. If a code occurs twice, the second value uses the old `sidXgidXqid` key with the corresponding suffix.
- In LimeSurvey 7, ordered ranking codes become `RANK_1`, `RANK_2`, etc. as in LimeSurvey 6. Unfilled positions are null. Malformed ranking data stops delivery and is logged without the answer values.
- AutoWebhook uses the effective LimeSurvey settings for inherited assessment mode and anonymity. Review the survey group defaults before deploying this update.
- Assessments use each stored field, including subquestions, multiple-choice weights and dual scales. Scores can differ from 1.6, which looked up only the bare question title. Review any workflow conditions based on scores. The calculation does not run other plugins' custom assessment hooks.
- Anonymous responses never perform a participant lookup. The top-level email is null and any token column is omitted. For other surveys the full response can include metadata and tokens. Review what the receiver should store.
- An absent saved response or a missing required field map stops delivery. Delivery errors are logged without automatic retries.

### Offline tests

In the source checkout run `php -n tests/compatibility.php 6` and `php -n tests/compatibility.php 7`. Pass the corresponding LimeSurvey `application/libraries/PluginManager` directory as an optional second argument to load the actual plugin interface, base class and API. These tests use synthetic database records, field maps and a fake HTTP transport. They do not load a live site.

## Global Settings

Configure these under **Plugin Manager → AutoWebhook → Settings**:

| Setting | Description |
|---|---|
| **Default Webhook URL** | The URL called on every completed survey (unless overridden per survey). |
| **HTTP Method** | `POST` (default) or `GET`. POST sends a JSON body; GET appends parameters to the URL. |
| **API Key** | Optional. If set, each request includes `x-limesurvey-header-auth: <value>` for endpoint authentication. |
| **Include response data** | When enabled, the full answer set is included in the payload under `responses`. |
| **Include assessment score** | When enabled, the assessment score is included in the payload under `assessment_score` (if available). |
| **Request timeout (seconds)** | Maximum seconds to wait for the endpoint. Default: `10`. |
| **Log level** | Controls plugin logging verbosity: `Errors only`, `Warnings and errors`, or `Verbose (trace, warnings, errors)`. |

## Per-Survey Settings

Open a survey → **Settings → Survey Settings → AutoWebhook**:

| Setting | Description |
|---|---|
| **Enable webhook for this survey** | Toggle the webhook on/off per survey. |
| **Webhook URL (overrides global)** | Leave empty to fall back to the global URL. |
| **HTTP Method (overrides global)** | Choose `POST` or `GET`, or keep empty to use the global setting. |
| **API Key (overrides global)** | Leave empty to use the global API key. |
| **Include response data (overrides global)** | Set to `Enabled`/`Disabled`, or leave empty to use the global setting. |
| **Include assessment score (overrides global)** | Set to `Enabled`/`Disabled`, or leave empty to use the global setting. |
| **Request timeout in seconds (overrides global)** | Leave empty to use the global timeout. |

## Payload Format (POST)

```json
{
  "event": "afterSurveyComplete",
  "survey_id": 123456,
  "response_id": 42,
  "timestamp": "2026-05-05T10:00:00Z",
  "participant_email": "user@example.com",
  "assessment_score": 87,
  "responses": {"CHOICE": "A", "MULTI_RED": "Y", "RANK_1": "b", "RANK_2": "a"}
}
```

- `participant_email` is only present when the response is linked to a token entry. Otherwise, it is `null`.
- `responses` is only present when **Include response data** is enabled.
- `assessment_score` is only present when **Include assessment score** is enabled and a score is available.

## Header Authentication

When an **API Key** is configured, validate the `x-limesurvey-header-auth` header on your endpoint:

```php
$incomingApiKey = $_SERVER['HTTP_X_LIMESURVEY_HEADER_AUTH'] ?? '';
if (!hash_equals($yourApiKey, $incomingApiKey)) {
  http_response_code(401);
  exit('Invalid API key');
}
```

## Security Notes

- URL validation blocks common private IPv4 literals and localhost. It does not resolve DNS. Restrict outbound access to approved receivers at the network layer.
- TLS certificate verification is enforced for `https://` endpoints.
- HTTP redirects are disabled to prevent open-redirect SSRF bypasses.
- Treat the plugin settings table and its backups as sensitive. The password input alone does not guarantee encrypted storage. Use HTTPS POST to keep answers out of URL logs.

## Logs

Plugin activity is written to `<limesurvey>/tmp/runtime/plugin.log`.  
Filter with: `Select-String "AutoWebhook" .\tmp\runtime\plugin.log`

## License

[GNU General Public License v3.0 or later](LICENSE).
