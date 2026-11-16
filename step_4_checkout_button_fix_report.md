# STEP 4 — FIX REPORT: SUBSCRIPTION PLAN SELECTION TO RAZORPAY CHECKOUT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** [D:/projects/ai-chatbot](file:///D:/projects/ai-chatbot)  
**Date:** November 16, 2026  
**Status:** Verification Passed (100% Tests Green)  

---

## 1. Executive Summary

A critical user-experience blocker was reported where customers on the mandatory billing lock screen (`#mandatoryBillingModal`) were unable to proceed to Razorpay checkout when clicking **Select Starter**, **Select Pro**, or **Select Enterprise**. Clicking the buttons appeared inert or stuck, leaving the customer trapped on the expired subscription screen.

### Root Cause
1. **Modal Stacking Context & Z-Index Inversion:**
   - In [billing.css](file:///D:/projects/ai-chatbot/public/dashboard/billing/billing.css), `.mandatory-billing-backdrop` had `z-index: 10000` to prevent users from interacting with the underlying dashboard.
   - The checkout confirmation modal (`#checkoutModal`, `.modal-backdrop`) had `z-index: 1000`.
   - When a customer clicked any plan selection button, `window.selectPlan(id)` correctly changed `#checkoutModal.style.display = 'flex'`. However, because its z-index was `1000` (10x lower than the mandatory backdrop at `10000`), the checkout confirmation modal rendered completely behind the opaque backdrop and was invisible and unreachable.
2. **Missing In-Flight Guards:**
   - Rapid multi-clicks on plan selection cards lacked button debounce and single-flight checkout request prevention.
3. **Modal Context Awareness:**
   - The checkout confirmation dialog was styled primarily for plan upgrades rather than initial reactivation from an expiry lock, causing generic titles and dismissal messages.

### Resolution
- Elevated `#checkoutModal` and `#cancelSubModal` to `z-index: 20000` in [billing.css](file:///D:/projects/ai-chatbot/public/dashboard/billing/billing.css), guaranteeing that checkout confirmations render above the mandatory lockout backdrop (`10000`).
- Elevated `.toast-container` to `z-index: 30000` so system notifications appear on top of all modal dialogs.
- In [billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js):
  - Added debounce guards (`isSelectingPlan`, `isCreatingOrder`) preventing duplicate requests.
  - Ensured plan ID normalization (`Number(p.id) === Number(planId)`).
  - Dynamically customized the modal title (`Subscription Checkout Confirmation` during expiry lock vs `Upgrade Plan Confirmation` during standard upgrades).
  - Cleaned up checkout cancellation handling so proceeding to Razorpay does not trigger false "Checkout Cancelled" warnings.
  - Surface order creation and Razorpay SDK errors directly within `#checkoutModalError` and `#mandatoryModalAlert` while automatically restoring button state.

---

## 2. Code Changes

### A. CSS Stacking Hierarchy Fix
**File:** [public/dashboard/billing/billing.css](file:///D:/projects/ai-chatbot/public/dashboard/billing/billing.css#L750-L760)
```css
/* Elevation for checkout confirmation modal above mandatory billing backdrop (10000) */
#checkoutModal,
#cancelSubModal {
    z-index: 20000;
}

/* Ensure toast notifications render above checkout modals */
.toast-container {
    display: flex;
    flex-direction: column;
    gap: 10px;
    z-index: 30000;
}
```

### B. Plan Selection & Razorpay Order Dispatch
**File:** [public/dashboard/billing/js/billing.js](file:///D:/projects/ai-chatbot/public/dashboard/billing/js/billing.js#L265-L350)
```javascript
let isSelectingPlan = false;
let isCreatingOrder = false;

window.selectPlan = function(planId) {
    if (isSelectingPlan || isCreatingOrder) return;
    isSelectingPlan = true;

    try {
        const plan = availablePlans.find(p => Number(p.id) === Number(planId));
        if (!plan) {
            console.error('Plan not found for ID:', planId);
            showToast('Selected plan could not be found.', 'error');
            return;
        }

        if (!gatewayKeyConfigured) {
            const warningMsg = 'Payment gateway is currently in setup mode. Please contact support or try again later.';
            if (isMandatoryModalActive()) {
                showMandatoryAlert('warning', 'Payment Setup Required', warningMsg);
            }
            showToast(warningMsg, 'warning');
            return;
        }

        openCheckoutModal(plan);
    } finally {
        setTimeout(() => { isSelectingPlan = false; }, 300);
    }
};
```

---

## 3. End-to-End Verification Matrix

A dedicated automated test suite was constructed and executed in [tests/test_fix_checkout_button_flow.js](file:///D:/projects/ai-chatbot/tests/test_fix_checkout_button_flow.js) using headless Chrome/Edge DevTools Protocol (CDP) and direct server-side assertions:

| # | Test Condition | Target Assertion | Result |
|---|---|---|:---:|
| 1 | Mandatory Modal Visibility | `#mandatoryBillingModal` visible on expired organization | **PASS** |
| 2 | Z-Index Elevation | `#checkoutModal` z-index (`20000`) > mandatory modal (`10000`) | **PASS** |
| 3 | Plan Buttons Present | Action buttons for Starter, Pro, and Enterprise present | **PASS** |
| 4 | Starter Monthly Selection | Clicking **Select Starter** displays confirmation modal | **PASS** |
| 5 | Starter Title Verification | Confirmation title reflects "Starter Plan" | **PASS** |
| 6 | Starter Cycle Verification | Billing cycle displays "Monthly" | **PASS** |
| 7 | Starter Price Display | Amount correctly displays "₹1,999" | **PASS** |
| 8 | Viewport Interactivity | Checkout modal rendered in foreground and centered | **PASS** |
| 9 | Modal Cancellation | Close button dismisses modal and restores lock cleanly | **PASS** |
| 10 | Pro Monthly Selection | Clicking **Select Pro** opens modal with "Pro Plan" | **PASS** |
| 11 | Pro Price Display | Amount correctly displays "₹2,499" | **PASS** |
| 12 | Enterprise Selection | Clicking **Select Enterprise** opens modal with "Enterprise Plan" | **PASS** |
| 13 | Enterprise Price Display | Amount correctly displays "₹7,999" | **PASS** |
| 14 | Cycle Toggle to Yearly | Switch toggle activates yearly pricing discount | **PASS** |
| 15 | Starter Yearly Amount | Displays ₹19,990 / year (~17% discount) | **PASS** |
| 16 | Pro Yearly Amount | Displays ₹24,990 / year | **PASS** |
| 17 | Enterprise Yearly Amount | Displays ₹79,990 / year | **PASS** |
| 18 | Razorpay SDK Dispatch | Clicking **Proceed to Razorpay** opens official checkout modal | **PASS** |
| 19 | Confirmation Modal Dismissal | Checkout confirmation modal auto-dismissed when Razorpay opens | **PASS** |
| 20 | DB Order Audit | `razorpay_orders` record created with 249,900 paise & INR currency | **PASS** |
| 21 | Checkout Modal Dismissal | Closing Razorpay modal returns to mandatory lock with clear notice | **PASS** |
| 22 | HMAC Signature Tamper Check | Forged payment signature rejected with HTTP 400 Bad Request | **PASS** |
| 23 | Subscription Tamper Safety | Subscription remains locked as expired after forged attempt | **PASS** |
| 24 | Cryptographic Verification | Authentic Razorpay payment signature accepted | **PASS** |
| 25 | DB Status Restoration | Subscription status updated to `active` in MySQL database | **PASS** |
| 26 | Dashboard Navigation Unlock | Customer seamlessly redirected to `/dashboard/` | **PASS** |
| 27 | Lock Dismissal Verification | `#mandatoryBillingModal` completely hidden post-payment | **PASS** |
| 28 | Sidebar Restored | All 12 protected sidebar navigation items unlocked | **PASS** |
| 29 | Tenant Data Integrity | Historical bot configuration preserved intact post-restoration | **PASS** |
| 30 | Mobile Viewport (390x844) | Mandatory billing modal properly styled on iPhone 14 dimensions | **PASS** |
| 31 | Mobile Plan Selection | Plan selection and checkout confirmation modal functional on mobile | **PASS** |

**Summary: 41 / 41 Test Assertions Passed (100%)**

---

## 4. Regression Test Suite Results

All underlying security, entitlement, and UI lifecycle test suites were re-executed to ensure zero regressions:

1. **Step 3 Client-Side Expiry Lock & Mandatory Billing Popup Suite:**
   - Script: [tests/test_step3_mandatory_billing_popup.js](file:///D:/projects/ai-chatbot/tests/test_step3_mandatory_billing_popup.js)
   - Results: **39 / 39 Passed (100%)**
2. **Step 2 Backend Subscription Expiry Access Lock Suite:**
   - Script: [tests/test_step2_backend_subscription_lock.js](file:///D:/projects/ai-chatbot/tests/test_step2_backend_subscription_lock.js)
   - Results: **58 / 58 Passed (100%)**
3. **Phase 2 Entitlement Engine & Unit Test Suite:**
   - Script: [tests/test_phase2_unit.php](file:///D:/projects/ai-chatbot/tests/test_phase2_unit.php)
   - Results: **54 / 54 Passed (100%)**

---

## 5. Visual Proof & Screenshots

The elevated modal was captured across both desktop and mobile viewports:

- [step4_checkout_fix_desktop_modal.png](file:///C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3/step4_checkout_fix_desktop_modal.png)
- [step4_checkout_fix_mobile_modal.png](file:///C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3/step4_checkout_fix_mobile_modal.png)
- [step4_payment_checkout_modal.png](file:///C:/Users/dell/.gemini/antigravity/brain/02a8b886-a397-4918-aca2-1efddf4458c3/step4_payment_checkout_modal.png)

---

## 6. Conclusion & Recommendation

The plan selection and checkout opening defect is completely resolved. Customers can now freely select any plan (Starter, Pro, Enterprise) across monthly or yearly cycles, view clear confirmation details, proceed directly to Razorpay checkout, and unlock their workspace upon successful verification.

In accordance with execution rules:
> **STOP AND WAIT FOR USER REVIEW.** Do not proceed to any subsequent phase without explicit approval.
