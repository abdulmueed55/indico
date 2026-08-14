# Indico Bulk Email Tool

Send bulk emails to Indico event registrants through the Indico platform's own email system. Emails come from Indico's official address — no SMTP setup needed.

## Quick Start

```bash
git clone https://github.com/abdulmueed55/indico.git
cd indico
php -S localhost:8000
```

Open **http://localhost:8000** in your browser.

## Requirements

- PHP 8.0+ with `curl` extension
- An Indico API token (see setup below)

## Setup

1. Log in to your Indico instance (e.g. `indico.un.org`)
2. Go to **My Profile** → **API Tokens**
3. Create a new token with **Event registrants** scope
4. Paste the token in the tool's Connection Settings

## How It Works

1. **Connect** — Enter your Indico URL and API token
2. **Fetch** — Paste the event registration URL, the tool fetches all registrants via API
3. **Send** — Compose your email and send to all registrants at once

Emails go through Indico's own email system, so recipients see the official Indico sender address.

## CSV Fallback

If the API isn't available, export participants from Indico as CSV and upload it in the tool. The CSV must have an `Email` column.

## Files

```
index.php       — Main web interface
config.php      — Configuration (JSON file storage, no database)
indico-api.php  — Indico HTTP API client
style.css       — UI styles
data/           — Auto-created, stores config and send logs (gitignored)
```

## Security

- API token is stored locally in `data/config.json` (gitignored)
- No external dependencies — just PHP + curl
- No database required
