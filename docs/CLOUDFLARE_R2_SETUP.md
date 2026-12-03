# Cloudflare R2 & Global Runtime Rendering Setup

This guide explains how to configure **Cloudflare R2** for the Global Runtime Rendering System (`App\Services\R2StorageService` and `App\Services\RuntimeThemeService`).

## 1. Create a Cloudflare R2 Bucket
1. Log in to the **Cloudflare Dashboard** and navigate to **R2 Object Storage**.
2. Click **Create bucket** and choose a bucket name (e.g., `monkitx-runtime-assets`).
3. Keep the location on **Automatic** (`R2_REGION=auto`).

## 2. Create an R2 API Token
1. In **R2 Object Storage**, select **Manage R2 API Tokens** → **Create API token**.
2. Set permissions to **Object Read & Write** scoped to your bucket (`monkitx-runtime-assets`).
3. Copy:
   - **Account ID** (from the R2 overview / S3 API endpoint `https://<ACCOUNT_ID>.r2.cloudflarestorage.com`)
   - **Access Key ID**
   - **Secret Access Key**

## 3. Configure Environment Variables (`.env`)
Add or update the following keys in `.env` (never commit `.env` to Git):

```env
R2_ACCOUNT_ID=your_cloudflare_account_id
R2_ACCESS_KEY_ID=your_r2_access_key_id
R2_SECRET_ACCESS_KEY=your_r2_secret_access_key
R2_BUCKET=monkitx-runtime-assets
R2_REGION=auto
R2_ENDPOINT=
R2_PUBLIC_URL=
R2_MAX_UPLOAD_BYTES=5242880
```

- **`R2_ENDPOINT`**: Leave empty to automatically use `https://<R2_ACCOUNT_ID>.r2.cloudflarestorage.com`. Set explicitly only if using a custom S3-compatible endpoint.
- **`R2_PUBLIC_URL`**: Optional custom domain or `r2.dev` URL. Even when empty, assets are served securely through `/api/runtime/asset.php?id=<asset_id>` with `ETag` caching and organization-level access control.
- **`R2_MAX_UPLOAD_BYTES`**: Maximum allowed upload size in bytes (default `5242880` = 5 MB).

## 4. Database Migration
Run the migration runner to create `runtime_assets` and `runtime_themes`:

```bash
php database/migrate.php
```

## 5. Verification
1. Open **Super Admin → Settings → 1. General Platform** and verify the **R2 Connected** badge appears.
2. Upload a logo or favicon, customize theme colors/CSS/HTML, and click **Save & Publish Global Theme**.
3. Open another tab (e.g., `/dashboard/` or `/login/`) and confirm the theme updates apply live without a full page reload.
