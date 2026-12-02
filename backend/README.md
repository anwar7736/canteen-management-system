<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400"></a></p>

<p align="center">
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/laravel/framework.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 1500 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[Many](https://www.many.co.uk)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[OP.GG](https://op.gg)**
- **[CMS Max](https://www.cmsmax.com/)**
- **[WebReinvent](https://webreinvent.com/?utm_source=laravel&utm_medium=github&utm_campaign=patreon-sponsors)**
- **[Lendio](https://lendio.com)**
- **[Romega Software](https://romegasoftware.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Browser notifications and scheduled mail

Run database migrations, then generate VAPID credentials with `php artisan push:generate-vapid-keys`. Add the printed `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY`, and a real `VAPID_SUBJECT` (a `mailto:` address or HTTPS URL) to the backend environment. Keep the private key secret. Browser notifications require HTTPS, except on localhost.

On XAMPP for Windows, if OpenSSL cannot create the key, set `OPENSSL_CONF` in the same PowerShell session before running the command: `$env:OPENSSL_CONF='C:\xampp\apache\conf\openssl.cnf'`.

## Presentation realtime chat (Pusher)

The member-to-tenant-admin chat is available from the member navigation's **Chat with admin** link and the tenant-admin **Member chats** page. Existing tenant-admin/platform-admin support conversations also receive live message updates. Messages are persisted in Laravel; Pusher carries private-channel events containing message IDs, not message bodies. Run `php artisan migrate` before trying the chat.

Create a Pusher Channels app, then enter its app ID, key, secret, and cluster in Platform Admin → Settings → Pusher settings. The secret is encrypted in the platform integration settings table; only the app key and cluster are provided to chat clients. Run `php artisan migrate` before saving these settings. To use backend `.env` values instead, select **Use Pusher settings from the backend environment file** and set `BROADCAST_DRIVER=pusher` plus `PUSHER_APP_ID`, `PUSHER_APP_KEY`, `PUSHER_APP_SECRET`, and `PUSHER_APP_CLUSTER` in `backend/.env`. Private-channel authorization is proxied through the authenticated Next.js session and Laravel Sanctum. Without complete Pusher credentials, messages still persist and can be loaded by refreshing, but realtime updates are disabled.

The Laravel scheduler must run every minute in production. It sends monthly statement emails on the last day of the month at 22:00 Asia/Dhaka, reminds members whose settled payments are below BDT 1,500 on day 11 at 08:00, and deactivates members still below that threshold on day 16 at 08:00.

## Canteen assistant (n8n + Gemini)

The platform admin can manage the n8n webhook URL and optional shared secret at `/platform/settings`. The URL must use HTTPS except for localhost during development. Secrets are encrypted in the database, never returned to the browser, and can be changed or explicitly removed; leave the secret field blank to retain the current value. If no database settings have been saved yet, `N8N_ASSISTANT_WEBHOOK_URL` and `N8N_ASSISTANT_WEBHOOK_TOKEN` are used as initial fallback values. A shared secret is optional; when configured, require the matching bearer token in the n8n Webhook node. Keep the webhook private and use HTTPS in production. Keep Gemini credentials inside n8n's credential store, never in the frontend or repository.

Import [`n8n/assistant.workflow.json`](./n8n/assistant.workflow.json) into the existing n8n instance. Before activating it, configure the Webhook node to use the same bearer token if a secret is set in platform settings; leave webhook authentication disabled only when the optional secret is intentionally unset. Assign a Header Auth credential to the Gemini HTTP Request node (`x-goog-api-key` with the Gemini API key). The workflow uses `/webhook/canteen-assistant`; configure its full URL in `/platform/settings`. It is imported inactive and configured not to retain successful or failed execution payloads. This one workflow receives a server-supplied panel (`member`, `tenant_admin`, or `platform_admin`) and applies separate system instructions and response types. The assistant is instructed to understand Bengali script, English, Banglish/romanized Bengali, and code-switching, reply in the user's language, normalize Bengali numerals and dates to the response schema, preserve negation, and ask for clarification instead of guessing ambiguous action details.

Tenant admins manage up to 30 published FAQ entries from `/admin/faqs`. Only published entries for the authenticated tenant are sent as untrusted reference data; FAQ text must not contain personal/member/payment data or secrets. Members can request meal-activity or payment-summary reports; tenant admins can also request a bazar-cost report, for a maximum 366-day period. Report types and dates are validated by Laravel, and report data is queried only after confirmation. Member reports are limited to the authenticated member. Tenant-admin reports aggregate only the current tenant and omit names, contact details, and transaction identifiers. Arbitrary SQL and cross-tenant records are never available to the assistant.

Authenticated assistant endpoints send up to eight recent chat messages and a Dhaka-local date. Member chat includes verified meal-order rules; tenant-admin chat receives FAQ, report, announcement, bazar-cost, member-directory/status, meal-settings, and delivery-management capabilities; platform-admin chat receives notice and tenant-status draft capabilities. No user/tenant identifiers, account details, payment history, or order history are sent to Gemini. A tenant admin can request `list_members` or `list_delivery_partners`; Laravel returns these tenant-scoped records directly to the authenticated browser, never through n8n or Gemini. Tenant member names, usernames, and token numbers, plus delivery-partner names and phone numbers, are redacted before forwarding. Platform recipients and tenant-status targets are selected separately in the UI and never sent to the model. Common email addresses, Bangladeshi mobile numbers, card-like digit sequences, and explicitly labelled passwords, tokens, OTPs, and verification codes are redacted before forwarding. Browser speech-to-text submits only the recognized transcript to the existing assistant endpoint; audio is not sent to the n8n webhook. Do not enter sensitive information in assistant messages; n8n execution retention should also be configured to avoid storing successful input/output payloads. The workflow must answer only from supplied verified facts and tenant FAQ content; otherwise it should say it does not have confirmed information.

Payment diagnostics run directly in Laravel and are read-only; payment records and transaction details are not sent to Gemini. A tenant admin can inspect a tenant-scoped list and status guidance, but must verify any gateway/bank discrepancy manually. Enabled admin actions are tenant announcements to active members, tenant notices to all active platform administrators, platform notices to explicitly selected active tenant admins, tenant-scoped bazar-cost create/update/archive/restore, read-only member listing, confirmed member activation/deactivation, existing weekday meal-menu updates, partial meal-rate/ordering-deadline updates, confirmed delivery-rate updates, and delivery-partner listing/create/edit/activation/deactivation. Platform admins can suspend or reactivate one locally selected tenant. Tenant-status changes use 15-minute server-side drafts, exact status previews, and stale-value checks at confirmation; suspended tenants are excluded from tenant-scoped API access and scheduled tenant jobs, and reactivation restores access without changing tenant data or subscriptions. Meal and delivery setting changes use 15-minute server-side drafts with exact before/after previews, tenant scoping, and stale-value checks at confirmation; changing a meal rate also recalculates the total and Bangla display value. Partner names and phone numbers are loaded or entered only in the authenticated browser and are redacted before chat is forwarded to n8n/Gemini. Partner deactivation is reversible and preserves historical order associations; hard deletion is not available. Tenant-to-platform notices appear in the platform notification inbox and use browser push when enabled. Member status changes use 15-minute server-side drafts and an exact local preview; deactivation revokes the member's API tokens, and reactivation is available through the same flow. Confirmed actions are recorded in `assistant_action_audits`; confirmed audit rows retain a content hash rather than duplicate action content. Announcements use the existing in-app/browser-push notification path. The scheduler removes abandoned expired drafts daily. Member add/edit/delete, payment-status changes, billing mutations, and tenant creation/deletion are not enabled through the assistant.

The webhook returns JSON using this shape:

```json
{
  "type": "faq",
  "message": "A concise answer grounded in the canteen FAQ.",
  "order_draft": null,
  "report_draft": null,
  "action_draft": null
}
```

`type` may be `faq`, `clarification`, `meal_order_draft`, `report_draft`, or `action_draft`, depending on the panel. Tenant/platform assistant responses cannot contain meal-order drafts. For a member order draft, return `order_draft` with `meal_given_date` (`YYYY-MM-DD`), integer `lunch` and `dinner` quantities from 0 to 5 (at least one must be non-zero), boolean `parcel`, and optional `notes`. For a report draft, return only `report_type` (`meal_activity` or `payment_summary` for members; tenant admins may also request `bazar_costs`), `from_date`, and `to_date`. Notice action drafts use `action`, `title`, and `body` (`send_platform_admin_notice` targets all active platform administrators; platform-admin notices target only tenant admins selected separately in the UI); bazar-cost drafts use an allowlisted action plus `date`, and `name`/`amount` when creating or updating; delivery-rate drafts may use `default_charge` for `update_delivery_rate`; partner-list requests use only `action: "list_delivery_partners"`; partner add/edit requests use only `create_delivery_partner` or `update_delivery_partner` and let the browser collect/select details locally; partner status requests use `action: "set_delivery_partner_status"` and `status` (`active` or `inactive`) without a partner identifier. Set unrelated draft fields to `null`. Never select recipients, return partner names/phones/IDs, execute actions, or claim completion. Laravel validates every response and requires a separate server-side draft and explicit confirmation before generating reports or applying writes. The n8n workflow must not perform mutations or access the database. Treat user text as untrusted input and return only the agreed JSON response.
