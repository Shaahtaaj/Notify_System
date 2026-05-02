# Notify System SMS Gateway

Zero-cost PHP/MySQL SMS notification module for student attendance and exam results. The project is built for a local Android SMS bridge, so the PHP dashboard sends HTTP requests to a phone on the same network instead of using paid cloud APIs.

## What is included

- Personalized SMS templating with placeholders like `{student_name}` and `{attendance_percentage}`
- Bulk dispatch queue that sends one student at a time
- Mandatory throttling with `sleep()` between each SMS request
- MySQL logging for every attempt in `sms_logs`
- Admin dashboard to filter students by class, trigger a batch, and watch live progress

## Folder layout

- `config/config.php`: local database and Android gateway settings
- `database/schema.sql`: tables plus starter seed data
- `src/App/Services`: dispatch logic, templating, and gateway transport
- `api/`: AJAX endpoints for queue creation, processing, and status polling
- `index.php`: admin dashboard

## Setup

1. Create or import the database using `database/schema.sql`.
2. Review `config/config.php` and update:
   - MySQL credentials
   - `sms_gateway.base_url`
   - `sms_gateway.endpoint`
   - request field names if your Android gateway app expects different keys
3. Connect the Android phone and the PC to the same WiFi or LAN.
4. Install an Android SMS gateway app that exposes a local HTTP API.
5. Start Apache and MySQL in XAMPP, then open `http://localhost/Notify_System/`.

## Gateway notes

The default configuration sends a `POST` request to:

```text
http://192.168.1.50:8080/send-sms
```

Payload keys are configurable:

- `phone_field`
- `message_field`
- `extra_payload`
- `payload_format` (`form` or `json`)

If your gateway app expects an auth token, set `auth_header` and `auth_token` in `config/config.php`.

## Suggested tests

1. Replace the sample student phone numbers with your own test numbers.
2. Dispatch a tiny class batch of 2 or 3 students.
3. Confirm:
   - the phone sends SMS through the SIM bundle
   - rows are added to `sms_logs`
   - success and failure counts update live in the dashboard
4. Run a bigger class batch and observe whether the 5-second delay is sufficient for your carrier.
