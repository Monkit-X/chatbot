# Razorpay Payment Gateway & Billing Setup Guide

This guide explains how to configure and activate the **Razorpay Payment Gateway** for the Monk IT X AI Chatbot SaaS platform.

---

## 1. Overview of Billing Architecture

The billing system implements an authoritative, server-verified checkout and subscription model:
- **Server-Side Order Creation:** Orders are created through the Razorpay REST API using the backend `RAZORPAY_KEY_ID` and `RAZORPAY_KEY_SECRET`.
- **Frontend Razorpay Checkout SDK:** Opens the secure payment modal prefilled with organization and plan metadata.
- **HMAC SHA-256 Signature Verification:** Paid entitlements and subscriptions are **never** activated on client callbacks alone. The backend authoritatively verifies `hash_hmac('sha256', order_id . '|' . payment_id, key_secret)`.
- **Dedicated Webhook Processing:** Webhooks at `/api/billing/webhook.php` process asynchronous gateway events (`payment.captured`, `payment.failed`, `order.paid`) with signature verification against `RAZORPAY_WEBHOOK_SECRET` and deduplication (replay protection).

---

## 2. Step-by-Step Razorpay Dashboard Configuration

### Step 2.1: Access the Razorpay Dashboard
1. Log in to your [Razorpay Dashboard](https://dashboard.razorpay.com/).
2. Toggle the switch in the top header to **Test Mode** (for sandbox verification).

### Step 2.2: Generate API Keys
1. Navigate to **Account & Settings** > **API Keys** (under *Website and app settings*).
2. Click **Generate Test Key** (or *Regenerate Key* if already created).
3. Copy both values:
   - **Key Id** (starts with `rzp_test_...` in test mode or `rzp_live_...` in live mode)
   - **Key Secret** (a confidential alphanumeric string)
   > ⚠️ **CRITICAL SECURITY NOTE:** Keep the `Key Secret` strictly private. Never commit it to Git, share it in chat, or embed it in frontend scripts.

### Step 2.3: Configure Webhook Endpoint
1. In the Razorpay Dashboard, navigate to **Account & Settings** > **Webhooks**.
2. Click **+ Add New Webhook**.
3. In the **Webhook URL** field, enter your public application webhook URL:
   ```text
   https://<your-domain-or-ngrok-subdomain>/api/billing/webhook.php
   ```
   *(For local testing with Docker, you can use a secure tunnel like ngrok: `https://xxxx.ngrok-free.app/api/billing/webhook.php`)*
4. Enter a strong random secret in the **Secret** field (e.g., a 32-character random string).
5. In the **Alert Email** field, enter your notification email.
6. Under **Active Events**, select the following supported events:
   - `payment.captured`
   - `payment.failed`
   - `order.paid`
   - `subscription.charged` (if recurring subscriptions enabled)
   - `subscription.cancelled` (if recurring subscriptions enabled)
   - `subscription.halted` (if recurring subscriptions enabled)
7. Click **Create Webhook**.

---

## 3. Server-Side Environment Configuration

1. In the root directory of the application (`D:\projects\ai-chatbot`), create or update your `.env` file (copied from `.env.example`).
2. Populate the Razorpay configuration variables:

```dotenv
# ==============================================================================
# Razorpay Payment Gateway Configuration
# ==============================================================================

# Your Razorpay Key ID
RAZORPAY_KEY_ID=rzp_test_xxxxxxxxxxxxxx

# Your Razorpay Key Secret (Server-side ONLY)
RAZORPAY_KEY_SECRET=your_razorpay_key_secret_here

# Your Razorpay Webhook Secret (Server-side ONLY)
RAZORPAY_WEBHOOK_SECRET=your_webhook_secret_here

# Master switch: set to true once credentials above are filled
PAYMENT_GATEWAY_ENABLED=true

# Mode: 'test' (sandbox) or 'live' (production)
PAYMENT_GATEWAY_MODE=test

# Application Public URL
APP_URL=http://localhost:8080

# Payment Currency
PAYMENT_CURRENCY=INR
```

3. Restart the PHP service container to apply the environment changes:
```bash
docker compose restart php
```

---

## 4. Sandbox Testing & Verification

When `PAYMENT_GATEWAY_MODE=test` is active:
1. Log in to the Customer Dashboard as an **Owner** user.
2. Navigate to **Billing** (`/dashboard/billing/`).
3. The dashboard will show the **Razorpay Test Sandbox Active** banner.
4. Click **Upgrade to Starter** or **Upgrade to Pro**.
5. The checkout confirmation modal will open with itemized pricing and GST breakdown.
6. Click **Proceed to Razorpay Checkout**.
7. In the Razorpay sandbox modal, use Razorpay test payment methods:
   - **Test Cards:** Razorpay sandbox test card numbers (e.g., `4111 1111 1111 1111`, any future expiry date, CVV `123`).
   - **Test NetBanking:** Select any bank and click **Success**.
   - **Test UPI:** Use `success@razorpay`.
8. Complete the payment. The backend will verify the HMAC signature and activate the subscription plan immediately.
9. A new tax invoice with a unique number (e.g., `INV-202610-A1B2C3`) will appear in the **Billing & Payment History** table.

---

## 5. Transitioning to Production (Live Mode)

Before accepting real payments:
1. Complete the Razorpay business KYC and account activation on the Razorpay Dashboard.
2. Switch the Razorpay Dashboard toggle to **Live Mode**.
3. Generate **Live API Keys** (`rzp_live_...`).
4. Configure a Live Webhook pointing to your production HTTPS domain.
5. Update your production `.env` file:
   ```dotenv
   RAZORPAY_KEY_ID=rzp_live_xxxxxxxxxxxxxx
   RAZORPAY_KEY_SECRET=your_live_key_secret
   RAZORPAY_WEBHOOK_SECRET=your_live_webhook_secret
   PAYMENT_GATEWAY_ENABLED=true
   PAYMENT_GATEWAY_MODE=live
   APP_URL=https://yourdomain.com
   ```
6. Verify your production database has run migration `015_billing_module.sql`.
7. Confirm that the SSL/TLS certificate is active on your production domain.
