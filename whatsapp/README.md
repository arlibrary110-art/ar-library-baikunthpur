AR LIBRARY WHATSAPP BOT — PHASE 1 (GENERAL ENQUIRY TEST)

This folder is an isolated PHP integration. It does not modify the existing website files.
It uses PHP stream HTTP requests, so it does not require adding the PHP cURL extension
or changing the existing Dockerfile.

Required Render environment variables:
WHATSAPP_VERIFY_TOKEN
WHATSAPP_ACCESS_TOKEN
WHATSAPP_PHONE_NUMBER_ID
WHATSAPP_APP_SECRET
OPENAI_API_KEY

Optional:
WHATSAPP_GRAPH_VERSION (default v24.0)
OPENAI_MODEL (default gpt-5-mini)

After deployment, callback URL:
https://ar-library-baikunthpur-1.onrender.com/whatsapp/webhook.php

IMPORTANT LIMITATIONS:
- Phase 1 handles text messages and general AI replies only.
- It does NOT yet read MongoDB or verify existing members.
- Do not tell members that it can retrieve fee, seat, attendance, or expiry data yet.
- Add Meta webhook subscription for the messages field and verify the app secret/signature.
- This synchronous handler is suitable for initial controlled testing, not high-volume production.
- Never commit tokens, app secrets, or OpenAI keys to GitHub.
- Test Meta webhook verification and a test WhatsApp message before enabling for customers.
