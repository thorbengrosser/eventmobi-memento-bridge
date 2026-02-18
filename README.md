# EventMobi → Memento bridge

A single PHP page that either (a) receives an EventMobi attendee ID, fetches their profile, and launches the personalized Memento SSO link or (b) displays a static Memento share URL button for events that don’t need SSO.

## Files
- `index.php` – main entry point (drop it anywhere PHP runs, e.g., https-enabled virtual host).

## Configuration
Set the following environment variables in your hosting control panel, `.htaccess`, or web server config (or provide them via `config.php`). Secrets should never live in version control.

| Variable | Description |
| --- | --- |
| `EVENTMOBI_API_KEY` | EventMobi personal access token for the event. *(SSO mode only)* |
| `EVENTMOBI_EVENT_ID` | Numeric EventMobi event ID. *(SSO)* |
| `EVENTMOBI_USER_PARAM` | Query parameter name EventMobi passes for the attendee ID (defaults to `people_id`). *(SSO)* |
| `EVENTMOBI_API_VERSION` | EventMobi API version, default `4`. *(SSO)* |
| `EVENTMOBI_IDENTIFIER_TYPE` | `people_id` (default) or `external_id`, matching the value EventMobi sends. *(SSO)* |
| `EVENTMOBI_API_BASE` | Optional override for the EventMobi API root (defaults to `https://uapi.eventmobi.com`). *(SSO)* |
| `MEMENTO_CONNECTOR` | Memento integration identity. *(SSO)* |
| `MEMENTO_PHOTOSPACE_ID` | Target Photospace ID. *(SSO)* |
| `MEMENTO_SECRET_TOKEN` | Memento integration secret token (used for the HMAC). *(SSO)* |
| `MEMENTO_BASE_URL` | Optional override for the SSO join endpoint (defaults to `https://memento.photo/partners/join-event`). *(SSO)* |
| `MEMENTO_SSO_ENABLED` | `true` (default) to run the SSO flow, `false` to skip EventMobi entirely and show a static button. |
| `MEMENTO_JOIN_URL` | Required when `MEMENTO_SSO_ENABLED=false`; e.g. `https://memento.photo/j/e9ImQcMf`. |
| `CTA_TITLE` / `CTA_SUBTITLE` / `CTA_BUTTON_LABEL` / `CTA_TIP_TEXT` | Optional overrides for the SSO call-to-action copy. |
| `CTA_SHARE_TITLE` / `CTA_SHARE_SUBTITLE` / `CTA_SHARE_BUTTON_LABEL` / `CTA_SHARE_TIP_TEXT` | Optional overrides for the share-link mode (fall back to the SSO strings). |
| `DEBUG` / `APP_DEBUG` | Set to `true` to log EventMobi responses to the browser console. |

### Local overrides
- Keep secrets out of git by setting env vars in your hosting panel or web server config.
- For local testing you can copy `config.php` (already populated with safe placeholders) and fill in your own values; the file is `.gitignore`’d so it won’t leak secrets.

Example Apache snippet:

```
SetEnv EVENTMOBI_API_KEY "your-api-key"
SetEnv EVENTMOBI_EVENT_ID "12345"
SetEnv EVENTMOBI_USER_PARAM "attendeeId"
SetEnv MEMENTO_CONNECTOR "my-connector"
SetEnv MEMENTO_PHOTOSPACE_ID "654321"
SetEnv MEMENTO_SECRET_TOKEN "supersecret"
SetEnv MEMENTO_SSO_ENABLED "true"
```

## Usage
1. Deploy `index.php` on a PHP-capable host (PHP 8.0+ recommended for JSON/HMAC extensions).
2. Configure the environment variables (or `config.php`) above.
3. Pick your mode:
   - **SSO mode (`MEMENTO_SSO_ENABLED=true`)** – Embed the page URL inside EventMobi and append the attendee variable, e.g. `https://yourdomain.com/memento-redirect?attendeeId={{user.id}}`. The script will:
     - Call EventMobi’s API to fetch first name, last name, email, and profile photo.
     - Build and sign the JSON payload required by Memento.
     - Display a customizable CTA card (overrides via the `CTA_*` variables) that works even when auto-redirects are blocked inside in-app browsers. If you add a `styles.css` next to `index.php`, it will be loaded automatically.
   - **Share-link mode (`MEMENTO_SSO_ENABLED=false`)** – Provide `MEMENTO_JOIN_URL` and embed the page as-is. The script simply shows the button pointing at that static link; EventMobi IDs/API keys are not required, and you can optionally tailor copy with the `CTA_SHARE_*` variables.

## Error handling
- Missing query parameter (SSO mode) → HTTP 400 with instructions.
- Missing config/env vars → HTTP 500 with specific message.
- EventMobi API errors → HTTP 502 summarizing the upstream issue.
- Missing attendee email → HTTP 409, since the email is mandatory for Memento SSO.

Errors are displayed inline and never leak secret values.
