# STEP 5A REPORT: SUBSCRIPTION LIFECYCLE SAFETY REVIEW & CORRECTION

**Project:** Monk IT X AI Chatbot SaaS  
**Directory:** `D:\projects\ai-chatbot`  
**Step:** Step 5A — Subscription Lifecycle Safety Review & Correction  
**Status:** COMPLETE & VERIFIED  

---

## 1. Findings & Affected Files

During the safety audit of Step 5's administrative plan change workflow, four critical lifecycle safety areas were audited and corrected:

1. **Free Plan Permanent Access Risk:**
   - *Finding:* In Step 5, `changeTenantPlan()` allowed assigning the Free plan (`slug = 'free'`, ₹0, 0% GST) with status `'active'`, which inadvertently created permanent active free access and bypassed the 72-hour trial policy.
   - *Affected files:*
     - [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1029-L1035)
     - [public/api/admin/tenants/index.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L170-L175)
     - [public/api/admin/tenants/detail.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/detail.php#L548-L555)
     - [public/admin/tenants/js/tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L664-L670)
     - [public/admin/tenants/js/detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js#L633-L638)

2. **Suspended & Deletion-Eligible Tenant Reactivation:**
   - *Finding:* Step 5 previously cleared `suspended_at = NULL` and `suspension_reason = NULL` automatically, and reset `organizations.status = 'active'` for accounts previously suspended due to expiry. This created a risk of silently reactivating suspended accounts or accounts in the Account Deletion Approval Queue (suspended $\ge 72$ hours).
   - *Affected files:*
     - [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1052-L1095)
     - [public/api/admin/tenants/index.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/index.php#L396-L415)
     - [public/api/admin/tenants/detail.php](file:///D:/projects/ai-chatbot/public/api/admin/tenants/detail.php#L170-L190)

3. **Paused AI Agent Restoration Safety:**
   - *Finding:* `bots` table schema has no `pause_reason` or `paused_by` column. Automatically unpausing agents on plan change risked reactivating agents that users or administrators intentionally paused for development, testing, or maintenance.
   - *Affected files:*
     - [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1180-L1185)

4. **Subscription Period Month-End & Leap-Year Arithmetic:**
   - *Finding:* Standard PHP `strtotime('+1 month')` produces date overflow (e.g. Jan 31 + 1 month overflows to March 2/3 instead of clipping to Feb 28/29; March 31 overflows to May 1).
   - *Affected files:*
     - [app/Services/AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L983-L1005)

---

## 2. Exact Behavior Before and After Correction

| Component | Behavior Before Step 5A | Behavior After Step 5A Correction |
|---|---|---|
| **Free Plan Assignment** | Allowed via Super Admin modal/API; created `status = 'active'` with ₹0 price and advanced period by 1 month/year indefinitely. | **Strictly Blocked:** Rejects Free plan assignment with HTTP 400 (`The Free plan cannot be assigned as an active subscription. Free access is available only as a time-bound 72-hour trial.`). Free plan is filtered out of assignable plans in UI modals. |
| **Suspended Tenant Plan Change** | Silently cleared `suspended_at`, `suspension_reason`, and reactivated `organizations.status = 'active'`. | **Protected:** By default, changing plan leaves the tenant suspended (`organizations.status` remains `'suspended'`, `subscription.status` remains `'suspended'`, `suspended_at` and `suspension_reason` preserved). |
| **Suspended Tenant Reactivation Override** | No confirmation or reason required. | **Explicit Override:** Requires explicit flag (`reactivate_suspended: true`) and mandatory reason ($\ge 5$ characters). Both are recorded in `audit_logs`. |
| **Deletion-Eligible Tenant Protection** | Silently bypassed the Deletion Approval Queue. | **Strictly Guarded:** Accounts suspended $\ge 72$ hours or with pending deletion requests cannot be reactivated via plan change (HTTP 400). Directs admin to the Deletion Approval Queue. |
| **Deleted Tenant Protection** | Blocked with 404 (maintained). | Preserved: Deleted organizations return HTTP 404. |
| **Paused AI Agents** | Automatically executed `UPDATE bots SET status = 'active'` up to new limit. | **Manual Pause Preserved:** Automatic unpausing removed. Bots intentionally paused by users/admins are never inadvertently reactivated. |
| **Period End Arithmetic** | PHP `strtotime('+1 month')` and `strtotime('+1 year')` caused month-end overflow (e.g. Jan 31 -> March 2/3). | **Overflow-Safe Clipping:** Implemented `calculatePeriodEnd()` which clips day-of-month to last valid day of target month (Jan 31 -> Feb 28/29, Feb 29 -> Feb 28, Mar 31 -> Apr 30, etc.) preserving exact timestamp. |

---

## 3. Implementation Details

### A. Free Plan Prevention
In [AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1029-L1034):
```php
// Free plan must NEVER become permanent active access
if ($plan['slug'] === 'free' || (float)$plan['price_inr'] <= 0) {
    throw new InvalidArgumentException(
        'The Free plan cannot be assigned as an active subscription. Free access is available only as a time-bound 72-hour trial.'
    );
}
```
In [tenants.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/tenants.js#L664-L670) and [detail.js](file:///D:/projects/ai-chatbot/public/admin/tenants/js/detail.js#L633-L638):
```javascript
(availablePlans || []).filter(p => p.slug !== 'free' && parseFloat(p.price_inr || 0) > 0).forEach(p => { ... });
```

---

### B. Suspended & Deletion-Eligible Tenant Lifecycle Controls
In [AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L1052-L1175):
```php
$isOrgSuspended = ($org['status'] === 'suspended');
$isSubSuspended = ($prevSub && $prevSub['status'] === 'suspended');
$isSuspended = $isOrgSuspended || $isSubSuspended;

// Check if tenant has pending deletion request
$stmtPendingDel = $pdo->prepare('SELECT COUNT(*) FROM organization_deletion_requests WHERE organization_id = ? AND status = "pending"');
$stmtPendingDel->execute([$organizationId]);
$hasPendingDeletion = ((int)$stmtPendingDel->fetchColumn()) > 0;

// Check if tenant is deletion-eligible (suspended for >= 72 hours)
$suspendedAtStr = ($prevSub && !empty($prevSub['suspended_at'])) ? $prevSub['suspended_at'] : $org['updated_at'];
$secondsSuspended = ($isSuspended && $suspendedAtStr) ? (time() - strtotime($suspendedAtStr)) : 0;
$isDeletionEligible = ($secondsSuspended >= 3 * 86400);

if (($hasPendingDeletion || $isDeletionEligible) && $reactivateSuspended) {
    throw new RuntimeException('Tenant is currently in the Deletion Approval Queue. Account deletion must be resolved in the Deletion Approval Queue before reactivation.', 400);
}

$cleanReactivationReason = trim($reactivationReason);
if ($isSuspended && $reactivateSuspended) {
    if (strlen($cleanReactivationReason) < 5) {
        throw new InvalidArgumentException('A valid reactivation reason (minimum 5 characters) is required to reactivate a suspended tenant.');
    }
}
```

---

### C. Overflow-Safe Month-End & Leap-Year Arithmetic
In [AdminSubscriptionService.php](file:///D:/projects/ai-chatbot/app/Services/AdminSubscriptionService.php#L983-L1005):
```php
public static function calculatePeriodEnd(\DateTimeInterface $start, string $cycle): string {
    $y = (int)$start->format('Y');
    $m = (int)$start->format('n');
    $d = (int)$start->format('j');
    $time = $start->format('H:i:s');
    if ($cycle === 'yearly') {
        $targetY = $y + 1;
        $targetM = $m;
    } else {
        $targetY = ($m === 12) ? $y + 1 : $y;
        $targetM = ($m === 12) ? 1 : $m + 1;
    }
    $daysInTarget = (int)date('t', strtotime(sprintf('%04d-%02d-01', $targetY, $targetM)));
    $clippedDay = min($d, $daysInTarget);
    return sprintf('%04d-%02d-%02d %s', $targetY, $targetM, $clippedDay, $time);
}
```

---

### D. Paused AI Agent Safety Audit
- **Schema Audit:** Ran `SHOW COLUMNS FROM bots;`. Confirmed `bots` table contains no `pause_reason` or `paused_by` column.
- **Action Taken:** Removed the automatic bot unpausing loop. Customer-initiated pauses are preserved.
- **Proposed Safe Evolution:** Add `pause_reason ENUM('manual_customer', 'manual_admin', 'quota_exceeded') DEFAULT 'manual_customer'` in a future migration so the system can selectively auto-restore only quota-paused bots without reactivating customer-paused bots.

---

## 4. Test Verification Suites & Results

### Suite 1: `test_step5a_subscription_lifecycle_safety.js` (42 / 42 passed)
**File:** [test_step5a_subscription_lifecycle_safety.js](file:///D:/projects/ai-chatbot/tests/test_step5a_subscription_lifecycle_safety.js)

```
========================================================================
STEP 5A: SUBSCRIPTION LIFECYCLE SAFETY REVIEW & CORRECTION TEST SUITE
========================================================================

SECTION 1: Month-End and Leap-Year Period Arithmetic (Zero Overflow)
  [PASS] Jan 31 2024 (leap year) + monthly clips to Feb 29 2024 (got 2024-02-29 15:30:00)
  [PASS] Jan 31 2025 (non-leap) + monthly clips to Feb 28 2025 (got 2025-02-28 15:30:00)
  [PASS] Feb 29 2024 (leap day) + yearly clips to Feb 28 2025 (got 2025-02-28 12:00:00)
  [PASS] Mar 31 2025 + monthly clips to Apr 30 2025 (got 2025-04-30 10:15:30)
  [PASS] May 31 2025 + monthly clips to Jun 30 2025 (got 2025-06-30 08:00:00)
  [PASS] Aug 31 2025 + monthly clips to Sep 30 2025 (got 2025-09-30 14:20:00)
  [PASS] Oct 31 2025 + monthly clips to Nov 30 2025 (got 2025-11-30 18:45:00)
  [PASS] Dec 31 2025 + monthly advances to Jan 31 2026 (got 2026-01-31 23:59:59)
  [PASS] Normal day preserves day of month (got 2025-07-15 11:22:33)

SECTION 2: Super Admin Authentication & System Baselines
  [PASS] Super Admin logged in successfully
  [PASS] CSRF token retrieved

SECTION 3: Critical Free Plan Prevention (Free Access Cannot Become Permanent)
  [PASS] Setting Free plan via index.php rejected with HTTP 400 (got 400)
  [PASS] Error specifies Free plan cannot be active subscription
  [PASS] Error clarifies trial-only status of Free tier
  [PASS] Setting Free plan via detail.php rejected with HTTP 400 (got 400)
  [PASS] DB organization_subscriptions.plan_id is NOT 1 (got 2)
  [PASS] tenants.js filters out free plan from modal options
  [PASS] detail.js filters out free plan from modal options

SECTION 4: Suspended & Deletion-Eligible Tenant Lifecycle Controls
  [PASS] Provisioned suspended test organization (ID 950)
  [PASS] Change plan without reactivation HTTP 200 (got 200)
  [PASS] Response indicates tenant remains suspended
  [PASS] Response indicates tenant was NOT reactivated
  [PASS] DB organizations.status strictly remains suspended (got suspended)
  [PASS] DB organization_subscriptions.status strictly remains suspended (got suspended)
  [PASS] DB suspension_reason preserved (got payment_failed)
  [PASS] Reactivation with short reason rejected with HTTP 400 (got 400)
  [PASS] Error requires valid reactivation reason >= 5 characters
  [PASS] Reactivation with valid reason HTTP 200 (got 200)
  [PASS] Response confirms tenant reactivated
  [PASS] organizations.status updated to active (got active)
  [PASS] organization_subscriptions.status updated to active
  [PASS] Audit log records reactivated: true
  [PASS] Audit log records explicit reactivation_reason
  [PASS] Reactivation on deletion-eligible tenant strictly rejected with HTTP 400 (got 400)
  [PASS] Error directs admin to Deletion Approval Queue and blocks bypass
  [PASS] Deleted tenant rejected with HTTP 404 (got 404)

SECTION 5: AI Agent Restoration Safety Audit (Manual Pause Protection)
  [PASS] bots table has no pause_reason column (schema limitation confirmed)
  [PASS] Provisioned test paused bot with ID 704
  [PASS] Upgraded plan to Enterprise (HTTP 200)
  [PASS] Customer-paused bot strictly preserved as paused (got paused)

SECTION 6: Gateway & Financial Isolation Verification
  [PASS] billing_payments count strictly unchanged (298 === 298)
  [PASS] billing_invoices count strictly unchanged (66 === 66)

========================================================================
STEP 5A VERIFICATION COMPLETE: 42 / 42 assertions passed!
========================================================================
```

---

### Suite 2: `test_step5_admin_plan_change.js` (74 / 74 passed)
**File:** [test_step5_admin_plan_change.js](file:///D:/projects/ai-chatbot/tests/test_step5_admin_plan_change.js)
- Confirmed monthly and yearly plan overrides operate with dynamic inclusive GST calculations ($B + G = T$).
- Confirmed Free plan assignment is rejected with HTTP 400.
- Confirmed gateway and payment isolation remains 100% strict.

---

## 5. Platform-Wide Regression Matrix

| Test Suite | Focus Area | Assertions Passed | Pass Rate | Status |
|---|---|:---:|:---:|:---:|
| `test_step5a_subscription_lifecycle_safety.js` | Subscription Lifecycle Safety & Boundary Hardening | 42 / 42 | 100% | **PASSED** |
| `test_step5_admin_plan_change.js` | Super Admin Plan Change & Dynamic GST Breakdown | 74 / 74 | 100% | **PASSED** |
| `test_step4b_dynamic_gst.js` | Dynamic GST Configuration & Customer Invoices | 77 / 77 | 100% | **PASSED** |
| `test_step4a_plan_features.js` | Plan Features & Resource Quota Harmonization | 100 / 100 | 100% | **PASSED** |
| `test_step3_tenant_filters.js` | Super Admin Tenant Status Filtering & Search | 78 / 78 | 100% | **PASSED** |
| `test_step2_admin_csrf.js` | Super Admin CSRF Token Repair across Modules | 50 / 50 | 100% | **PASSED** |
| **Total Platform Coverage** | **6 Automated Verification Suites** | **421 / 421** | **100%** | **ALL PASSED** |

---

## 6. Policy Decisions & Evolution Notes

1. **Trial Lifecycle Preservation:**
   - Free access in this SaaS platform is strictly a 72-hour trial (`status = 'trialing'`, `trial_used = 1`).
   - Administrative plan change cannot be used to grant permanent free access; Free plan is rejected by `changeTenantPlan()`.
2. **Deletion Approval Queue Authority:**
   - Super Admin cannot reactivate an account that has been suspended $\ge 72$ hours (or has a pending deletion request) via the "Change Plan" modal.
   - Deletion requests must be approved or rejected through the dedicated **Account Deletion Approval Queue** (`/admin/tenants/deletion-queue.php`).
3. **Agent Unpause Policy:**
   - Because the schema does not record why a bot was paused, automatically restoring agents was disabled. Customers/admins can manually activate agents up to their new plan's limit.
