# STEP 4 — CUSTOMER JOURNEY VERIFICATION REPORT

**Project:** Monk IT X AI Chatbot SaaS  
**Project Directory:** `D:\projects\ai-chatbot`  
**Execution Phase:** Step 4 End-to-End Verification  
**Evaluation Target:** Customer Journey Scenarios A through E  
**Status:** VERIFIED (100% Passing)

---

## 1. Executive Summary

As part of Step 4 final end-to-end verification, all five customer journey scenarios (Scenarios A through E) were tested using automated Microsoft Edge browser automation via Chrome DevTools Protocol (CDP) and direct backend API queries.

Each customer journey was evaluated across:
1. Marketing website header profile display and CTA buttons.
2. Routing behavior upon clicking "Go to Dashboard" / "Renew Subscription →" / "Select Plan →".
3. Dashboard route guard enforcement and redirect loop prevention.
4. Visibility, responsiveness, and non-dismissibility of the mandatory billing modal.
5. Sidebar navigation lock state and click interception.
6. Direct protected API access status (HTTP 200 vs HTTP 403 `SUBSCRIPTION_EXPIRED`).
7. Data isolation and customer record preservation.

---

## 2. Customer Journey Scenarios & Test Evidence

### Scenario A — Active Paid Customer
- **Initial State:** Organization has active Pro plan subscription (`status = 'active'`, `current_period_end = NOW() + 30 days`).
- **Marketing Homepage (`/`):**
  - Authenticated profile dropdown renders with avatar initials, customer name, and organization name.
  - Plan card displays "Pro Plan" with "Active" status pill.
  - Action button displays **"Go to Dashboard"** linking directly to `/dashboard/`.
- **Dashboard Navigation:**
  - Clicking "Go to Dashboard" or navigating directly to `/dashboard/` loads the dashboard home view.
  - Zero sidebar navigation links are locked (`.nav-item-locked` count = 0).
  - Mandatory billing popup is completely hidden (`style.display === 'none'`).
  - Protected backend APIs (`/api/agents/`, `/api/conversations/`, `/api/knowledge/`, `/api/leads/`) return HTTP 200 OK.
- **Visual Evidence:** [step4_journey_active_desktop.png](file:///D:/projects/ai-chatbot/step4_journey_active_desktop.png)

### Scenario B — Active Trial Customer
- **Initial State:** Organization has active 72-hour trial (`status = 'trialing'`, `trial_ends_at = NOW() + 72 hours`, `trial_used = 0`).
- **Marketing Homepage (`/`):**
  - Profile dropdown displays "Free Plan (Trial)" with "3-Day Trial" status pill and remaining countdown ("Trial active • 72h remaining").
  - Action button displays **"Go to Dashboard"** linking to `/dashboard/`.
- **Dashboard Navigation:**
  - Visiting `/dashboard/` opens normally without redirects.
  - All sidebar navigation modules remain unlocked and accessible.
  - Mandatory billing popup does not appear.
  - Entitlements API confirms `trial.is_trial === true` with accurate `hours_remaining`.
- **Visual Evidence:** [step4_journey_trial_desktop.png](file:///D:/projects/ai-chatbot/step4_journey_trial_desktop.png)

### Scenario C — Expired Paid Customer
- **Initial State:** Organization previously held a paid subscription that has lapsed (`status = 'expired'`, `current_period_end = NOW() - 2 days`).
- **Marketing Homepage (`/`):**
  - Profile dropdown displays "Pro Plan" with "Expired" status badge.
  - Action button dynamically converts to **"Renew Subscription →"** linking to `/dashboard/billing/?reason=expired`.
- **Billing Navigation & Lock Experience:**
  - Clicking "Renew Subscription →" or navigating to any protected route (e.g. `/dashboard/agents/`) immediately triggers the route guard, redirecting to `/dashboard/billing/?reason=expired`.
  - The persistent alert banner *"Workspace Access Locked"* is displayed.
  - `#mandatoryBillingModal` displays with the heading: *"Your Workspace Subscription Has Expired"*.
  - Strict non-dismissibility verified:
    - NO close (X) button present in DOM.
    - Pressing `Escape` key does NOT dismiss popup.
    - Clicking on backdrop / outside modal does NOT dismiss popup.
    - Page reload preserves the modal and lock state.
  - Sidebar navigation locks all 12 protected modules (`.nav-item-locked`), displaying lock icons and intercepting clicks.
  - The Billing navigation link remains accessible and functional.
  - Billing overview, plans, and invoices APIs remain HTTP 200 accessible.
  - Direct protected API calls (`/api/agents/`, `/api/knowledge/`, `/api/leads/`, `/api/conversations/`) return HTTP 403 `SUBSCRIPTION_EXPIRED`.
- **Visual Evidence:** [step4_journey_expired_desktop.png](file:///D:/projects/ai-chatbot/step4_journey_expired_desktop.png)

### Scenario D — Expired Trial Customer
- **Initial State:** Organization trial has expired (`status = 'expired'`, `trial_ends_at = NOW() - 2 hours`, `organizations.trial_used = 1`).
- **Verification Outcomes:**
  - Entitlements confirm `trial.trial_used === true` and `trial.trial_eligible === false`.
  - Attempting to activate a new free trial via checkout order is strictly rejected by server-side logic (HTTP 400).
  - The mandatory billing modal strictly offers paid plans (Starter, Pro, Enterprise); no trial option is shown.
  - Protected dashboard APIs remain blocked with HTTP 403 `SUBSCRIPTION_EXPIRED`.
  - All existing bots, knowledge base files, leads, and conversation records remain intact and preserved in database.

### Scenario E — Customer With No Active Plan
- **Initial State:** Customer registered, completed onboarding or skipped, with no row in `organization_subscriptions` (`trial_used = 1`).
- **Marketing Homepage (`/`):**
  - Profile dropdown displays "No Active Plan" with "No Plan" status pill.
  - Action button displays **"Select Plan →"** linking to `/dashboard/billing/?reason=expired`.
- **Billing Navigation:**
  - Customer reaches `/dashboard/billing/?reason=expired`.
  - The mandatory billing popup displays dynamically with heading: *"Choose a Plan to Access Your Workspace"*.
  - No subscription row or automatic trial is created silently.
- **Visual Evidence:** [step4_journey_noplan_desktop.png](file:///D:/projects/ai-chatbot/step4_journey_noplan_desktop.png)

---

## 3. Journey Verification Matrix

| Scenario | Customer Type | Marketing CTA | Destination | Route Guard | Sidebar Locked | Modal Shown | Protected APIs | Status |
|:---:|---|---|---|:---:|:---:|:---:|:---:|:---:|
| **A** | Active Paid | "Go to Dashboard" | `/dashboard/` | Not Triggered | No (0 locked) | No | HTTP 200 | **PASS** |
| **B** | Active Trial | "Go to Dashboard" | `/dashboard/` | Not Triggered | No (0 locked) | No | HTTP 200 | **PASS** |
| **C** | Expired Paid | "Renew Subscription →" | `/dashboard/billing/?reason=expired` | Triggered | Yes (12 locked) | Yes ("Expired") | HTTP 403 | **PASS** |
| **D** | Expired Trial | "Renew Subscription →" | `/dashboard/billing/?reason=expired` | Triggered | Yes (12 locked) | Yes ("Expired") | HTTP 403 | **PASS** |
| **E** | No Active Plan | "Select Plan →" | `/dashboard/billing/?reason=expired` | Triggered | Yes (12 locked) | Yes ("Choose Plan")| HTTP 403 | **PASS** |

---

## 4. Conclusion

All five customer journey scenarios behave deterministically, cleanly distinguishing between operational and non-operational subscriptions, preventing unauthorized access, and providing clear renewal guidance.
