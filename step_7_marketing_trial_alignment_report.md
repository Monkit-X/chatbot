# STEP 7: FREE PLAN, TRIAL RULES & MARKETING COPY HARMONIZATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Reference Issues:** Issue 3 from Platform Audit (`step_1_complete_platform_issue_audit.md`)  
**Status:** COMPLETE & VERIFIED (Zero regressions)  
**Date:** 2026-11-18  

---

## 1. Executive Summary

During Step 7, all customer-facing marketing copy, pricing presentation, terms of service, FAQs, signup banners, and Admin UI plan labels were systematically audited and harmonized with the authoritative database subscription engine and trial business rules.

Prior to this step, several legacy marketing claims contradicted the core platform architecture:
- Marketing pages advertised an obsolete **"Try any plan free for 14 days"** claim, whereas paid plans offer no free trial and the platform enforces an explicitly activated **3-day (72-hour)** trial on the Free tier.
- An annual savings badge claimed **"Save 20%"**, while the authoritative database pricing establishes annual pricing at 10x monthly (16.67% / ~17% savings).
- A legacy **"Growth"** tier was referenced in pricing meta tags, Terms of Service, and admin script logic, despite being retired in favor of Enterprise.
- Obsolete **₹999 / ₹9,990** placeholders remained in the Super Admin plan creation modal.
- Pro plan AI agent quotas in the customer dashboard upgrade modal showed an outdated count of 4 instead of 10.
- Admin tenant management lacked styling for Free plan tenants (`.plan-pill-free`), falling back to Starter.

All 12 items outlined in Step 7 have been resolved, verified with an automated test suite ([tests/test_step7_marketing_trial_alignment.js](file:///d:/projects/ai-chatbot/tests/test_step7_marketing_trial_alignment.js) — 82 / 82 assertions passed), and confirmed with zero changes to backend subscription, billing, payment, trial duration, or quota logic.

---

## 2. Canonical Business Rules & Database Pricing Single Source of Truth

The MySQL `plans` table is the single source of truth for all plan pricing, quotas, and trial configurations.

### Authoritative Database Plan Configuration (`plans` table)

| Plan | Monthly Price (`price_inr`) | Annual Price (`yearly_price_inr`) | Annual Savings | Trial Days (`trial_days`) | Trial Eligible | Max Agents | Monthly Messages | Max Team | Storage (MB) | GST Rate (`gst_rate_percent`) | Checkout Type |
|---|---|---|---|---|---|---|---|---|---|---|---|
| **Free** | ₹0.00 | ₹0.00 | N/A | **3 days (72h)** | **1** | 1 | 200 | 1 | 1 MB | 0.00% | Explicit Trial Activation (`/signup/?action=trial`) |
| **Starter** | ₹1,999.00 | ₹19,990.00 | ~17% (16.67%) | 0 | 0 | 2 | 5,000 | 3 | 25 MB | 18.00% | Direct Paid Checkout (`/signup/?plan=starter`) |
| **Pro** | ₹2,499.00 | ₹24,990.00 | ~17% (16.67%) | 0 | 0 | 10 | 25,000 | 15 | 250 MB | 18.00% | Direct Paid Checkout (`/signup/?plan=pro`) |
| **Enterprise** | ₹7,999.00 | ₹79,990.00 | ~17% (16.67%) | 0 | 0 | 50 | 50,000 | -1 (Unlimited) | 1,024 MB (1 GB) | 18.00% | Direct Paid Checkout (`/signup/?plan=enterprise`) |

### Core Business Rules Enforced
1. **Free Plan (3-Day Trial Only):**
   - The Free Plan provides an explicitly activated 3-day (72-hour) trial.
   - Signup or login alone does not activate trial access.
   - Only one trial is allowed per organization (`trial_used` flag enforced).
   - Never described as permanently free or unlimited.
2. **Paid Plans (Direct Paid Checkout):**
   - Starter, Pro, and Enterprise do not offer a free trial.
   - Customers selecting a paid plan proceed directly to checkout.
   - No language suggests trying paid plans for free.
3. **Dynamic GST Compatibility (Step 4B):**
   - Base plan prices are displayed without hardcoded tax calculation.
   - Dynamic GST breakdown (18.00% on paid plans, 0.00% on Free) is computed per database configuration.
   - Tax disclaimer explicitly notes dynamic GST calculation at checkout.
4. **Annual Discount Math:**
   - Yearly plan pricing equals 10 months of monthly pricing ($10 \times \text{monthly}$).
   - Discount is exactly $1 - \frac{10}{12} = 16.67\%$, presented accurately as **"Save ~17% on Annual"**.

---

## 3. Audit Findings: Discrepancies vs Corrective Actions

| File | Discrepancy Found | Corrective Action Taken |
|---|---|---|
| `public/index.html` (L198) | Claimed *"Try any plan free for 14 days. No credit card required to start."* | Replaced with *"Start with an explicitly activated 3-day (72-hour) trial on our Free Plan, or select a paid plan. Paid plans proceed directly to paid checkout without a trial."* |
| `public/index.html` (L206) | Discount badge stated *"Save 20%"*. | Corrected to *"Save ~17% on Annual"* (exact math: 16.67%). |
| `public/index.html` (L220) | Free plan price tag displayed `/month`. | Updated to `for 72 hours`. |
| `public/index.html` (L231) | Free button linked to `/signup/?plan=free` with text *"Get Started Free"*. | Updated to `/signup/?action=trial` with text *"Start 3-Day Free Trial"*. |
| `public/index.html` (L256, L282, L307) | Paid plan CTAs were generic; Pro CTA was commented out in HTML. | Uncommented Pro CTA; updated buttons to *"Purchase Starter"*, *"Purchase Pro"*, *"Purchase Enterprise"*. |
| `public/index.html` (L308) | Missing clear tax disclaimer. | Added dynamic GST note: `* All plan prices are in INR. GST is calculated dynamically per plan configuration at checkout (0% GST on Free, 18% GST on paid tiers).` |
| `public/pricing/index.html` (L7) | Meta description included retired *"Growth"* tier. | Updated to *"Free, Starter, Pro, and Enterprise tiers with Razorpay integration."* |
| `public/pricing/index.html` (L53-56) | Hero implied unmetered free access without clarifying trial or paid checkout. | Clarified 3-day explicitly activated trial on Free and direct paid checkout on paid tiers. |
| `public/pricing/index.html` (L62) | Discount badge stated *"Save 20% on Annual"*. | Corrected to *"Save ~17% on Annual"*. |
| `public/pricing/index.html` (L76, L100, L126, L151) | Plan descriptions did not clearly differentiate trial vs direct checkout. | Added explicit *"3-day trial"* and *"(Direct paid checkout)"* indicators. |
| `public/terms/index.html` (L80) | Referenced retired tiers: *"Paid tiers (Starter, Growth, Pro)"*. | Updated to *"Paid tiers (Starter, Pro, Enterprise)... Free Plan access provides an explicitly activated 3-day (72-hour) trial only; paid plans proceed directly to paid checkout without a trial."* |
| `public/faq/index.html` (L138) | Claimed Free tier is *"100% free with 100 messages per month and 5 documents"*. | Updated to reflect 3-day (72-hour) trial with 1 AI agent, 200 messages/month, and 1 MB storage, noting paid plans require direct checkout. |
| `public/signup/index.html` (L80, L109) | Claimed *"100 free AI messages every month included"*. | Updated to *"3-day Free Plan trial with 200 AI messages included"* and *"Instant setup. Test with our 3-day Free Trial or select a paid plan."* |
| `public/dashboard/agents/index.html` (L418) | Pro plan upgrade modal listed `4 AI Agents`. | Corrected to `10 AI Agents` (matching database schema from Step 4A). |
| `public/marketing/js/marketing.js` (L219, L522, L592) | Checked `plan.slug === 'growth'` for featured styling. | Cleaned up so only `plan.slug === 'pro'` receives featured styling. |
| `public/admin/tenants/js/tenants.js` (L130) | Checked `growth` and lacked `free` plan pill handling. | Added `free` detection mapping to `plan-pill-free`, removed `growth`. |
| `public/admin/components/admin-common.css` (L1032) | Missing `.plan-pill-free` style rule. | Added `.plan-pill-free` badge styling (`#e0e7ff` bg, `#4338ca` text, `#c7d2fe` border). |
| `public/admin/billing/js/billing.js` (L667-668) | Create Plan modal defaulted price placeholders to `999` and `9990`. | Updated placeholders to `1999` and `19990`. |

---

## 4. CTA Flow & Routing Architecture

### Anonymous Visitors (Marketing Homepage & Pricing Page)
```mermaid
flowchart TD
    Visitor[Anonymous Visitor] --> Selection{Choose Plan}
    Selection -->|Free Plan| FreeCTA["CTA: Start 3-Day Free Trial<br/>href='/signup/?action=trial'"]
    Selection -->|Starter Plan| StarterCTA["CTA: Purchase Starter<br/>href='/signup/?plan=starter&cycle=...'"]
    Selection -->|Pro Plan| ProCTA["CTA: Purchase Pro<br/>href='/signup/?plan=pro&cycle=...'"]
    Selection -->|Enterprise Plan| EnterpriseCTA["CTA: Purchase Enterprise<br/>href='/signup/?plan=enterprise&cycle=...'"]

    FreeCTA --> SignupPage["/signup/ Page<br/>(Stores action=trial in sessionStorage)"]
    StarterCTA --> SignupPagePaid["/signup/ Page<br/>(Stores plan & cycle in sessionStorage)"]

    SignupPage --> CompleteAuth["Account Creation / Verification"]
    CompleteAuth --> TriggerTrialModal["Explicit 72-Hour Trial Confirmation Modal<br/>(Requires explicit user opt-in)"]
    TriggerTrialModal --> ActiveTrial["Organization in 72-Hour Trial Status"]

    SignupPagePaid --> CompleteAuthPaid["Account Creation / Verification"]
    CompleteAuthPaid --> DirectPaidCheckout["Direct Razorpay Checkout Modal<br/>(No Trial — Dynamic GST Calculation)"]
```

### Authenticated Customers (`marketing-auth.js`)
When an authenticated customer visits marketing pages:
- **Free Plan CTA** is hidden or directs them to `/dashboard/`.
- **Paid Plan CTAs** route directly to `/dashboard/billing/?plan=[slug]&cycle=[cycle]&checkout=1` to open the customer checkout modal instantly.

---

## 5. Verification Test Suite Results

The comprehensive test suite [tests/test_step7_marketing_trial_alignment.js](file:///d:/projects/ai-chatbot/tests/test_step7_marketing_trial_alignment.js) was executed against the running application.

```
================================================================
 STEP 7: FREE PLAN, TRIAL RULES & MARKETING COPY HARMONIZATION
================================================================

--- 1. Verification of 14-Day Trial Claim Removal ---
  [PASS] No misleading 14-day trial claim in public/index.html
  [PASS] No misleading 14-day trial claim in public/pricing/index.html
  [PASS] No misleading 14-day trial claim in public/faq/index.html
  [PASS] No misleading 14-day trial claim in public/signup/index.html
  [PASS] No misleading 14-day trial claim in public/features/index.html
  [PASS] No misleading 14-day trial claim in public/about/index.html
  [PASS] No misleading 14-day trial claim in public/integrations/index.html

--- 2. Free Plan 3-Day (72-Hour) Trial Consistency ---
  [PASS] public/index.html Free Plan specifies "for 72 hours"
  [PASS] public/index.html Free CTA says "Start 3-Day Free Trial"
  [PASS] public/pricing/index.html Free Plan specifies "for 72 hours"
  [PASS] public/pricing/index.html hero states "3-day (72-hour) Free Plan trial"
  [PASS] public/pricing/index.html Free CTA says "Start 3-Day Free Trial"
  [PASS] public/faq/index.html states "3-day (72-hour) trial"
  [PASS] public/signup/index.html badge highlights "3-day Free Plan trial"
  [PASS] public/marketing/js/marketing.js sets Free button to "Start 3-Day Free Trial"

--- 3. Trial Activation Explicit Action Verification ---
  [PASS] public/index.html Free CTA routes to explicit trial action (?action=trial)
  [PASS] public/pricing/index.html Free CTA routes to explicit trial action (?action=trial)
  [PASS] public/faq/index.html clarifies trial is explicitly activated
  [PASS] public/pricing/index.html clarifies trial is explicitly activated

--- 4 & 5. Paid Plans Direct Checkout & No Free Trial Claims ---
  [PASS] public/index.html has "Purchase Starter" CTA
  [PASS] public/index.html has "Purchase Pro" CTA
  [PASS] public/index.html has "Purchase Enterprise" CTA
  [PASS] public/index.html hero explains paid plans proceed directly to paid checkout
  [PASS] public/pricing/index.html has "Purchase Starter" CTA
  [PASS] public/pricing/index.html has "Purchase Pro" CTA
  [PASS] public/pricing/index.html has "Purchase Enterprise" CTA
  [PASS] public/pricing/index.html describes paid plans with Direct paid checkout
  [PASS] No free trial claims on paid tiers in pricing page

--- 6. No Obsolete ₹999 Pricing Claims ---
  [PASS] public/index.html does not display ₹999
  [PASS] public/pricing/index.html does not display ₹999
  [PASS] public/admin/billing/js/billing.js does not default price to 999
  [PASS] public/admin/billing/js/billing.js does not default yearly price to 9990

--- 7. No Obsolete Growth Tier in Pricing Presentation ---
  [PASS] public/pricing/index.html meta description does not contain obsolete Growth tier
  [PASS] public/terms/index.html does not list Growth in active paid tiers
  [PASS] public/marketing/js/marketing.js does not check for growth tier
  [PASS] public/admin/tenants/js/tenants.js does not map growth tier

--- 8. Database Single Source of Truth Verification ---
  [PASS] Database Free plan price is ₹0
  [PASS] Database Free plan trial is 3 days (72 hours) and eligible
  [PASS] Database Starter plan is ₹1,999/mo and ₹19,990/yr
  [PASS] Database Pro plan is ₹2,499/mo and ₹24,990/yr
  [PASS] Database Enterprise plan is ₹7,999/mo and ₹79,990/yr
  [PASS] public/index.html displays DB monthly prices 1,999 / 2,499 / 7,999
  [PASS] public/pricing/index.html displays DB monthly prices 1,999 / 2,499 / 7,999
  [PASS] public/index.html displays accurate yearly discount: "Save ~17% on Annual"
  [PASS] public/pricing/index.html displays accurate yearly discount: "Save ~17% on Annual"
  [PASS] Public Plans API /api/billing/plans.php returns 200 OK
  [PASS] Plans API returns Starter price ₹1,999
  [PASS] Plans API returns Pro price ₹2,499
  [PASS] Plans API returns Enterprise price ₹7,999

--- 9. GST Presentation & Dynamic Compatibility ---
  [PASS] Free plan has 0.00% GST in database
  [PASS] Starter plan has 18.00% GST in database
  [PASS] Pro plan has 18.00% GST in database
  [PASS] Enterprise plan has 18.00% GST in database
  [PASS] public/index.html indicates GST is calculated dynamically with 18% on paid tiers
  [PASS] public/index.html indicates 0% GST on Free tier
  [PASS] public/pricing/index.html indicates GST is calculated dynamically with 18% on paid tiers

--- 10. CTA Routing Verification ---
  [PASS] public/index.html Free CTA links to /signup/?action=trial
  [PASS] public/index.html Starter CTA links to /signup/?plan=starter
  [PASS] public/index.html Pro CTA links to /signup/?plan=pro
  [PASS] public/index.html Enterprise CTA links to /signup/?plan=enterprise
  [PASS] public/pricing/index.html Free CTA links to /signup/?action=trial
  [PASS] public/pricing/index.html Starter CTA links to /signup/?plan=starter
  [PASS] public/pricing/index.html Pro CTA links to /signup/?plan=pro
  [PASS] public/pricing/index.html Enterprise CTA links to /signup/?plan=enterprise
  [PASS] Route /signup/ is reachable and returns HTTP 200

--- 11. Admin Tenant-Management Plan Pill Functionality ---
  [PASS] public/admin/components/admin-common.css contains .plan-pill-free style
  [PASS] public/admin/components/admin-common.css contains .plan-pill-starter style
  [PASS] public/admin/components/admin-common.css contains .plan-pill-pro style
  [PASS] public/admin/components/admin-common.css contains .plan-pill-enterprise style
  [PASS] Tenant plan "free" maps to plan-pill-free
  [PASS] Tenant plan "starter" maps to plan-pill-starter
  [PASS] Tenant plan "pro" maps to plan-pill-pro
  [PASS] Tenant plan "enterprise" maps to plan-pill-enterprise

--- 12. Backend Subscription & Quota Logic Preservation ---
  [PASS] SubscriptionEntitlementService preserves operational verification
  [PASS] SubscriptionEntitlementService preserves feature gating
  [PASS] SubscriptionEntitlementService preserves agent reconciliation
  [PASS] BillingService preserves dynamic GST rate resolution
  [PASS] BillingService preserves payment capture finalization
  [PASS] AdminSubscriptionService preserves plan change workflow
  [PASS] AdminSubscriptionService preserves suspended tenant safeguards
  [PASS] AdminSubscriptionService preserves authoritative suspension timestamp resolution
  [PASS] AdminSubscriptionService preserves 72-hour deletion eligibility safeguards

================================================================
 RESULTS: 82 passed, 0 failed (Total: 82)
================================================================
```

---

## 6. Regression Testing Summary

All test suites from previous steps were re-run to confirm zero regressions:

1. **Step 6 Customer Onboarding Completion Block:**
   - Suite: `tests/test_step6_onboarding_completion_block.js`
   - Result: **56 / 56 passed (100%)**
2. **Step 5A Subscription Lifecycle & Suspension Safeguards:**
   - Suite: `tests/test_step5a_final_verification.js`
   - Result: **31 / 31 passed (100%)**
3. **Step 4A Plan Features & Quota Hierarchy:**
   - Suite: `tests/test_step4a_plan_features.js`
   - Result: **100 / 100 passed (100%)**
4. **Step 3 Super Admin Tenant Filters & Search:**
   - Suite: `tests/test_step3_tenant_filters.js`
   - Result: **78 / 78 passed (100%)**

---

## 7. Security, Financial, and Operational Safety Review

1. **Payment & Gateway Isolation:**
   - No payment gateway credentials, webhook secrets, or Razorpay API payload builders were touched.
   - Dynamic GST breakdown introduced in Step 4B remains strictly database-driven (`plans.gst_rate_percent`).
2. **Entitlement Engine Integrity:**
   - Trial duration is immutably 72 hours (3 days) across all services.
   - One-trial-per-organization constraint remains fully enforced (`trial_used` check in `trial/activate.php`).
   - Feature gating, storage limits, and agent quotas remain strictly enforced by `SubscriptionEntitlementService`.
3. **Administrative Safeguards:**
   - CSRF protection from Step 2 remains active across all admin endpoints.
   - Suspended tenant safeguards and deletion approval queue checks from Step 5 & 5A remain active.

---

## 8. Summary of Modified Files

- [public/index.html](file:///d:/projects/ai-chatbot/public/index.html): Harmonized hero copy, 3-day Free trial indicators, annual discount badge, direct checkout CTAs, and dynamic GST tax note.
- [public/pricing/index.html](file:///d:/projects/ai-chatbot/public/pricing/index.html): Harmonized meta description, hero subtitle, annual discount badge, plan card headers, and dynamic GST tax note.
- [public/terms/index.html](file:///d:/projects/ai-chatbot/public/terms/index.html): Replaced retired Growth tier with Enterprise; added explicit 3-day Free trial and paid direct checkout terms.
- [public/faq/index.html](file:///d:/projects/ai-chatbot/public/faq/index.html): Harmonized billing FAQ to state 3-day Free trial with 1 agent, 200 messages/mo, 1 MB storage, and direct paid checkout on paid tiers.
- [public/signup/index.html](file:///d:/projects/ai-chatbot/public/signup/index.html): Harmonized signup card subtitle and badge to 3-day Free trial with 200 messages.
- [public/dashboard/agents/index.html](file:///d:/projects/ai-chatbot/public/dashboard/agents/index.html): Updated Pro plan upgrade modal agent quota to 10 AI Agents.
- [public/marketing/js/marketing.js](file:///d:/projects/ai-chatbot/public/marketing/js/marketing.js): Removed retired `growth` slug from featured badge logic.
- [public/admin/tenants/js/tenants.js](file:///d:/projects/ai-chatbot/public/admin/tenants/js/tenants.js): Added `.plan-pill-free` mapping and removed obsolete `growth` mapping.
- [public/admin/components/admin-common.css](file:///d:/projects/ai-chatbot/public/admin/components/admin-common.css): Added `.plan-pill-free` CSS badge styling.
- [public/admin/billing/js/billing.js](file:///d:/projects/ai-chatbot/public/admin/billing/js/billing.js): Updated Create Plan modal default price placeholders from `999`/`9990` to `1999`/`19990`.
- [tests/test_step7_marketing_trial_alignment.js](file:///d:/projects/ai-chatbot/tests/test_step7_marketing_trial_alignment.js): Automated test suite covering all 12 verification criteria.

---

## 9. Current Status & Next Steps

Step 7 is **COMPLETE**. All marketing copy, pricing presentation, terms, FAQs, and admin labels are harmonized with the authoritative backend subscription engine.

**Awaiting user approval before proceeding to any subsequent tasks.**
