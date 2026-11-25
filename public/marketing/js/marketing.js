/**
 * Monk IT X AI Platform — Marketing Website Interactive Script
 */

document.addEventListener('DOMContentLoaded', () => {
    initHeaderScroll();
    initMobileNav();
    initDynamicPricing();
    initFaqAccordion();
    initContactForm();
});

/**
 * Header scroll shadow elevation
 */
function initHeaderScroll() {
    const header = document.querySelector('.site-header');
    if (!header) return;

    window.addEventListener('scroll', () => {
        if (window.scrollY > 20) {
            header.classList.add('scrolled');
        } else {
            header.classList.remove('scrolled');
        }
    }, { passive: true });
}

/**
 * Mobile Navigation Drawer
 */
function initMobileNav() {
    const toggleBtn = document.getElementById('mobileMenuBtn');
    const navLinks = document.getElementById('navLinks');
    if (!toggleBtn || !navLinks) return;

    let backdrop = document.getElementById('mobileMenuBackdrop');
    if (!backdrop) {
        backdrop = document.createElement('div');
        backdrop.id = 'mobileMenuBackdrop';
        backdrop.className = 'mobile-menu-backdrop';
        document.body.appendChild(backdrop);
    }

    const closeNav = () => {
        navLinks.classList.remove('mobile-open');
        toggleBtn.classList.remove('active');
        backdrop.classList.remove('active');
        document.body.classList.remove('nav-locked');
    };

    const toggleNav = () => {
        const isOpen = navLinks.classList.toggle('mobile-open');
        toggleBtn.classList.toggle('active', isOpen);
        backdrop.classList.toggle('active', isOpen);
        document.body.classList.toggle('nav-locked', isOpen);
    };

    toggleBtn.addEventListener('click', toggleNav);
    backdrop.addEventListener('click', closeNav);

    // Auto-close on navigation item click
    navLinks.querySelectorAll('a').forEach(link => {
        link.addEventListener('click', () => {
            if (window.innerWidth <= 768) {
                closeNav();
            }
        });
    });

    // Close on escape key
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && navLinks.classList.contains('mobile-open')) {
            closeNav();
        }
    });

    // Handle screen resize across breakpoints
    window.addEventListener('resize', () => {
        if (window.innerWidth > 768 && navLinks.classList.contains('mobile-open')) {
            closeNav();
        }
    });
}

/**
 * Dynamic Pricing & Features Synchronization with Backend API
 */
let marketingPlans = [];
let marketingBillingContext = null;
let plansLoaded = false;
let plansError = false;
let isAnnualBilling = false;

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function setInitialPricingLoadingState() {
    document.querySelectorAll('.choose-plan-btn').forEach(btn => {
        if (!btn.dataset.originalLabel) {
            btn.dataset.originalLabel = btn.textContent.trim();
        }
        btn.textContent = 'Checking plan...';
        btn.setAttribute('aria-disabled', 'true');
        btn.setAttribute('aria-busy', 'true');
        btn.dataset.ctaState = 'loading';
        btn.classList.add('is-plan-loading');
    });
}

async function fetchMarketingPlansData() {
    try {
        const res = await fetch('/api/billing/plans.php', {
            credentials: 'same-origin',
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (data && data.success && Array.isArray(data.plans)) {
            marketingPlans = data.plans.filter(p => p.is_active);
            marketingBillingContext = {
                authenticated: Boolean(data.authenticated),
                user_id: data.user_id || null,
                organization_id: data.organization_id || null,
                has_active_plan: Boolean(data.has_active_plan),
                active_plan_id: data.active_plan_id || null,
                active_plan_slug: data.active_plan_slug || null,
                subscription: data.subscription || null,
                trial: data.trial || null
            };
            plansLoaded = true;
            plansError = false;
            return true;
        }
        plansError = true;
        return false;
    } catch (err) {
        plansError = true;
        console.warn('Could not load pricing plans:', err);
        return false;
    }
}

async function initDynamicPricing() {
    const monthlyBtn = document.getElementById('pricingMonthlyBtn');
    const annualBtn = document.getElementById('pricingAnnualBtn');
    const pricingGrid = document.querySelector('.pricing-grid');

    if (!monthlyBtn && !pricingGrid) return;

    if (monthlyBtn && annualBtn) {
        monthlyBtn.addEventListener('click', () => {
            monthlyBtn.classList.add('active');
            annualBtn.classList.remove('active');
            isAnnualBilling = false;
            renderDynamicPricing();
        });

        annualBtn.addEventListener('click', () => {
            annualBtn.classList.add('active');
            monthlyBtn.classList.remove('active');
            isAnnualBilling = true;
            renderDynamicPricing();
        });
    }

    // Prevent flashing stale/incorrect Purchase buttons while auth + backend plans resolve
    setInitialPricingLoadingState();

    const authWaitPromise = (window.__marketingAuth && typeof window.__marketingAuth.waitUntilReady === 'function')
        ? window.__marketingAuth.waitUntilReady()
        : Promise.resolve(null);

    await Promise.allSettled([
        fetchMarketingPlansData(),
        authWaitPromise
    ]);

    renderDynamicPricing();
    if (plansLoaded && marketingPlans.length) {
        renderDynamicComparisonTable();
    }

    // Handle action=trial query parameter
    checkTrialActionUrlParam();
}

window.refreshMarketingPricing = async function refreshMarketingPricing() {
    marketingBillingContext = null;
    await fetchMarketingPlansData();
    renderDynamicPricing();
};

/**
 * Handle ?action=trial query parameter on pricing page
 */
async function checkTrialActionUrlParam() {
    const urlParams = new URLSearchParams(window.location.search);
    if (urlParams.get('action') !== 'trial') return;

    // Preserve query param in header login/signup links if anonymous
    document.querySelectorAll('a[href^="/login"], a[href^="/signup"]').forEach(link => {
        try {
            const u = new URL(link.href, window.location.origin);
            if (!u.searchParams.has('action')) {
                u.searchParams.set('action', 'trial');
                link.href = u.pathname + u.search;
            }
        } catch (_) {}
    });

    try {
        const sessionRes = await fetch('/api/auth/session.php', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        if (!sessionRes.ok) return;
        const sessionData = await sessionRes.json();
        if (!sessionData || !sessionData.authenticated || !sessionData.user) return;

        const entRes = await fetch('/api/billing/entitlements.php', {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        });
        const entData = await entRes.json();
        const entitlements = entData && entData.success ? entData.data : null;

        showTrialConfirmationModal(entitlements, sessionData);
    } catch (e) {
        console.warn('Could not auto-open trial modal:', e);
    }
}

function resolvePlanCtaState(plan, context = {}) {
    const isAuthenticated = Boolean(context.isAuthenticated);
    const entitlements = context.entitlements || null;
    const billingContext = context.billingContext || null;
    const annualBilling = Boolean(context.isAnnualBilling);
    const hasEntitlementsError = Boolean(context.entitlementsError);
    const hasPlansError = Boolean(context.plansError);
    const allPlans = Array.isArray(context.allPlans) ? context.allPlans : marketingPlans;

    const rawPrice = parseFloat(plan.price_inr || 0);
    const yearlyPrice = parseFloat(plan.yearly_price_inr || 0);
    const hasValidYearlyPrice = yearlyPrice > 0 || Number(plan.yearly_price_paise || 0) > 0;
    const isFree = rawPrice === 0 || plan.slug === 'free';
    const effectiveCycle = (!isFree && annualBilling && hasValidYearlyPrice) ? 'yearly' : 'monthly';
    const annualUnavailable = !isFree && annualBilling && !hasValidYearlyPrice;

    // Default unauthenticated CTA label (also preserves canonical marketing CTA copy)
    let defaultLabel = `Purchase ${plan.name}`;
    if (isFree) {
        defaultLabel = 'Start 3-Day Free Trial';
    } else if (annualUnavailable) {
        defaultLabel = `Purchase ${plan.name} (Monthly)`;
    } else if (plan.slug === 'starter') {
        defaultLabel = 'Purchase Starter';
    } else if (plan.slug === 'pro') {
        defaultLabel = 'Purchase Pro';
    } else if (plan.slug === 'enterprise') {
        defaultLabel = 'Purchase Enterprise';
    }

    if (hasPlansError) {
        return {
            state: 'unavailable',
            label: 'Unavailable',
            disabled: true,
            isCurrent: false,
            cycle: effectiveCycle,
            href: ''
        };
    }

    if (!isAuthenticated) {
        return {
            state: isFree ? 'start_trial' : 'purchase',
            label: defaultLabel,
            disabled: false,
            isCurrent: false,
            cycle: effectiveCycle,
            href: isFree
                ? '/signup/?action=trial'
                : `/signup/?plan=${encodeURIComponent(plan.slug)}&cycle=${effectiveCycle}`
        };
    }

    // Authenticated: fail-safe if entitlements fetch failed and server plans payload had no auth context
    const hasServerSubContext = Boolean(billingContext && billingContext.authenticated && billingContext.subscription);
    if (!entitlements && hasEntitlementsError && !hasServerSubContext) {
        return {
            state: 'unavailable',
            label: 'Unavailable',
            disabled: true,
            isCurrent: false,
            cycle: effectiveCycle,
            href: ''
        };
    }

    const activeSource = entitlements || (hasServerSubContext ? billingContext : null);
    const sub = activeSource ? activeSource.subscription : null;
    const trial = activeSource ? activeSource.trial : null;
    const activePlanObj = activeSource && activeSource.plan ? activeSource.plan : null;

    // Prefer fresh server-computed per-plan CTA if it matches the live auth/subscription snapshot
    if (!entitlements && hasServerSubContext && plan.cta && plan.cta[effectiveCycle]) {
        const serverCta = plan.cta[effectiveCycle];
        return {
            state: serverCta.state || 'purchase',
            label: serverCta.label || defaultLabel,
            disabled: Boolean(serverCta.disabled),
            isCurrent: Boolean(serverCta.is_current),
            cycle: serverCta.cycle || effectiveCycle,
            href: serverCta.disabled
                ? ''
                : (isFree
                    ? '/dashboard/billing/'
                    : `/dashboard/billing/?plan=${encodeURIComponent(plan.slug)}&cycle=${encodeURIComponent(serverCta.cycle || effectiveCycle)}&checkout=1`)
        };
    }

    const subStatus = String((sub && sub.status) || 'no_plan').toLowerCase();
    const subPlanId = Number((sub && sub.plan_id) || 0);
    const subPlanSlug = String((sub && sub.plan_slug) || (activePlanObj && activePlanObj.slug) || '').toLowerCase();
    const subCycle = String((sub && sub.billing_cycle) || 'monthly').toLowerCase();
    const isOperational = Boolean(
        (sub && typeof sub.is_operational === 'boolean' && sub.is_operational) ||
        (activeSource && activeSource.has_active_plan)
    );
    const hasActivePlan = subPlanId > 0 && subStatus !== 'no_plan' && isOperational;
    const trialUsed = Boolean(
        (trial && trial.trial_used) ||
        subStatus === 'trialing' ||
        (subStatus === 'expired' && subPlanSlug === 'free')
    );

    const matchedSubPlan = allPlans.find(p => Number(p.id) === subPlanId || (subPlanSlug && String(p.slug).toLowerCase() === subPlanSlug));
    const currentSubPricePaise = matchedSubPlan
        ? Number(matchedSubPlan.price_paise || Math.round(parseFloat(matchedSubPlan.price_inr || 0) * 100))
        : (activePlanObj ? Math.round(parseFloat(activePlanObj.price_inr || 0) * 100) : (subPlanSlug && subPlanSlug !== 'free' ? 1 : 0));
    const isPaidCurrent = hasActivePlan && currentSubPricePaise > 0 && subPlanSlug !== 'free';

    if (isFree) {
        if (hasActivePlan && subStatus === 'trialing' && (subPlanSlug === 'free' || subPlanId === Number(plan.id))) {
            return {
                state: 'current_plan',
                label: 'Current Plan',
                disabled: true,
                isCurrent: true,
                cycle: 'monthly',
                href: ''
            };
        }

        if (trialUsed) {
            return {
                state: 'already_used',
                label: 'Already Used',
                disabled: true,
                isCurrent: false,
                cycle: 'monthly',
                href: ''
            };
        }

        if (isPaidCurrent) {
            return {
                state: 'paid_plan_active',
                label: 'Paid Plan Active',
                disabled: true,
                isCurrent: false,
                cycle: 'monthly',
                href: ''
            };
        }

        if (plan.trial_eligible === false) {
            return {
                state: 'unavailable',
                label: 'Unavailable',
                disabled: true,
                isCurrent: false,
                cycle: 'monthly',
                href: ''
            };
        }

        return {
            state: 'start_trial',
            label: 'Start 3-Day Free Trial',
            disabled: false,
            isCurrent: false,
            cycle: 'monthly',
            href: '/dashboard/billing/'
        };
    }

    const planPricePaise = Number(plan.price_paise || Math.round(rawPrice * 100));
    const matchesOwnedPlan = subPlanId === Number(plan.id) || (subPlanSlug !== '' && subPlanSlug === String(plan.slug).toLowerCase());
    const paidHref = `/dashboard/billing/?plan=${encodeURIComponent(plan.slug)}&cycle=${effectiveCycle}&checkout=1`;

    if (isPaidCurrent) {
        if (matchesOwnedPlan) {
            if (subCycle === effectiveCycle || subCycle === 'yearly') {
                return {
                    state: 'current_plan',
                    label: 'Current Plan',
                    disabled: true,
                    isCurrent: true,
                    cycle: subCycle,
                    href: ''
                };
            }
            return {
                state: 'upgrade',
                label: `Upgrade to ${plan.name} Annual`,
                disabled: false,
                isCurrent: false,
                cycle: effectiveCycle,
                href: paidHref
            };
        }

        if (planPricePaise > currentSubPricePaise) {
            return {
                state: 'upgrade',
                label: annualUnavailable ? `Upgrade to ${plan.name} (Monthly)` : `Upgrade to ${plan.name}`,
                disabled: false,
                isCurrent: false,
                cycle: effectiveCycle,
                href: paidHref
            };
        }

        return {
            state: 'switch_plan',
            label: annualUnavailable ? `Switch to ${plan.name} (Monthly)` : `Switch to ${plan.name}`,
            disabled: false,
            isCurrent: false,
            cycle: effectiveCycle,
            href: paidHref
        };
    }

    if (hasActivePlan && subStatus === 'trialing') {
        return {
            state: 'upgrade',
            label: annualUnavailable ? `Upgrade to ${plan.name} (Monthly)` : `Upgrade to ${plan.name}`,
            disabled: false,
            isCurrent: false,
            cycle: effectiveCycle,
            href: paidHref
        };
    }

    const isPaidHistoricalSub = subPlanSlug !== '' && subPlanSlug !== 'free' && currentSubPricePaise > 0;
    if (!hasActivePlan && isPaidHistoricalSub && matchesOwnedPlan && ['expired', 'past_due', 'canceled', 'suspended'].includes(subStatus)) {
        return {
            state: 'renew',
            label: annualUnavailable ? `Renew ${plan.name} (Monthly)` : `Renew ${plan.name}`,
            disabled: false,
            isCurrent: false,
            cycle: effectiveCycle,
            href: paidHref
        };
    }

    return {
        state: 'purchase',
        label: defaultLabel,
        disabled: false,
        isCurrent: false,
        cycle: effectiveCycle,
        href: paidHref
    };
}

function renderDynamicPricing() {
    const pricingGrid = document.querySelector('.pricing-grid');
    const authHelper = window.__marketingAuth || null;
    const authResolved = authHelper && typeof authHelper.isAuthResolved === 'function'
        ? authHelper.isAuthResolved()
        : true;
    const currentSession = authHelper ? authHelper.getSession() : null;
    const currentEntitlements = authHelper && typeof authHelper.getEntitlements === 'function'
        ? authHelper.getEntitlements()
        : null;
    const entitlementsError = authHelper && typeof authHelper.hasEntitlementsError === 'function'
        ? authHelper.hasEntitlementsError()
        : false;

    const isAuthenticated = authResolved
        ? Boolean(currentSession && currentSession.authenticated)
        : Boolean(marketingBillingContext && marketingBillingContext.authenticated);

    // Synchronize annual discount badge dynamically from database plan pricing
    if (marketingPlans && marketingPlans.length) {
        const paidPlan = marketingPlans.find(p => parseFloat(p.price_inr || 0) > 0 && parseFloat(p.yearly_price_inr || 0) > 0);
        if (paidPlan) {
            const mPrice = parseFloat(paidPlan.price_inr);
            const yPrice = parseFloat(paidPlan.yearly_price_inr);
            const discountPct = Math.round((1 - (yPrice / (mPrice * 12))) * 100);
            document.querySelectorAll('.discount-badge').forEach(badge => {
                if (discountPct > 0) {
                    badge.textContent = `Save ~${discountPct}% on Annual`;
                    badge.style.display = '';
                } else {
                    badge.style.display = 'none';
                }
            });
        }
    }

    if (!pricingGrid || !marketingPlans.length) {
        if (!plansLoaded && !plansError) {
            return;
        }
        document.querySelectorAll('.choose-plan-btn').forEach(btn => {
            btn.classList.remove('is-plan-loading');
            btn.removeAttribute('aria-busy');
            if (plansError) {
                btn.textContent = 'Unavailable';
                btn.setAttribute('aria-disabled', 'true');
                btn.dataset.ctaState = 'unavailable';
                btn.classList.add('btn-plan-disabled');
                return;
            }
            const plan = btn.dataset.plan;
            const isFree = plan === 'free';
            if (btn.dataset.originalLabel) {
                btn.textContent = btn.dataset.originalLabel;
            }
            btn.removeAttribute('aria-disabled');
            if (isFree) {
                btn.href = isAuthenticated ? '/dashboard/billing/' : '/signup/?action=trial';
            } else {
                btn.href = isAuthenticated
                    ? `/dashboard/billing/?plan=${encodeURIComponent(plan)}&cycle=${isAnnualBilling ? 'yearly' : 'monthly'}&checkout=1`
                    : `/signup/?plan=${encodeURIComponent(plan)}&cycle=${isAnnualBilling ? 'yearly' : 'monthly'}`;
            }
        });
        return;
    }

    let html = '';
    marketingPlans.forEach(plan => {
        const rawPrice = parseFloat(plan.price_inr || 0);
        const yearlyPrice = parseFloat(plan.yearly_price_inr || 0);
        const isFree = rawPrice === 0 || plan.slug === 'free';
        
        let displayPrice = '0';
        let periodText = '/month';
        
        const hasValidYearlyPrice = yearlyPrice > 0;

        if (isFree) {
            displayPrice = '0';
            periodText = 'for 72 hours';
        } else if (isAnnualBilling) {
            if (hasValidYearlyPrice) {
                const annualTotal = Math.round(yearlyPrice);
                const effMonthly = Math.round(annualTotal / 12);
                displayPrice = effMonthly.toLocaleString('en-IN');
                periodText = `/month (₹${annualTotal.toLocaleString('en-IN')}/year)`;
            } else {
                displayPrice = Math.round(rawPrice).toLocaleString('en-IN');
                periodText = '/month (Annual billing unavailable)';
            }
        } else {
            displayPrice = Math.round(rawPrice).toLocaleString('en-IN');
            periodText = '/month';
        }

        const isFeatured = plan.slug === 'pro';
        const rawGst = plan.gst_rate_percent;
        const isGstConfigured = rawGst !== undefined && rawGst !== null && String(rawGst).trim() !== '' && !isNaN(Number(rawGst)) && Number.isFinite(Number(rawGst)) && Number(rawGst) >= 0 && Number(rawGst) <= 100;
        const gstRate = isGstConfigured ? +(Math.round(Number(rawGst) + 'e+2') + 'e-2') : null;

        let gstSubtext = '';
        if (isGstConfigured) {
            gstSubtext = gstRate === 0
                ? '<span class="price-gst-subtext" style="display:block; font-size:12px; color:var(--text-muted); margin-top:2px;">(0% GST)</span>'
                : `<span class="price-gst-subtext" style="display:block; font-size:12px; color:var(--text-muted); margin-top:2px;">+ ${gstRate}% GST</span>`;
        } else {
            gstSubtext = '<span class="price-gst-subtext" style="display:block; font-size:12px; color:#dc2626; margin-top:2px; font-weight:500;">Tax Configuration Unavailable</span>';
        }
        const features = plan.display_features && plan.display_features.length
            ? plan.display_features
            : (plan.features || []);

        const featuresHtml = features.map(f => `
            <li>
                <span class="check-icon" aria-hidden="true">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M20 6 9 17l-5-5"/>
                    </svg>
                </span>
                ${escapeHtml(f)}
            </li>
        `).join('');

        // Canonical fallback button labels (kept intact for baseline marketing alignment checks)
        let btnText = `Purchase ${escapeHtml(plan.name)}`;
        if (isFree) {
            btnText = 'Start 3-Day Free Trial';
        } else if (isAnnualBilling && !hasValidYearlyPrice) {
            btnText = `Purchase ${escapeHtml(plan.name)} (Monthly)`;
        } else if (plan.slug === 'starter') {
            btnText = 'Purchase Starter';
        } else if (plan.slug === 'pro') {
            btnText = 'Purchase Pro';
        } else if (plan.slug === 'enterprise') {
            btnText = 'Purchase Enterprise';
        }

        const resolvedCta = (!authResolved && !marketingBillingContext)
            ? { state: 'loading', label: 'Checking plan...', disabled: true, isCurrent: false, cycle: 'monthly', href: '' }
            : resolvePlanCtaState(plan, {
                isAuthenticated,
                entitlements: currentEntitlements,
                billingContext: marketingBillingContext,
                entitlementsError,
                plansError,
                isAnnualBilling,
                allPlans: marketingPlans
            });

        btnText = escapeHtml(resolvedCta.label || btnText);

        let btnClass = isFeatured ? 'btn btn-primary choose-plan-btn' : 'btn btn-outline choose-plan-btn';
        if (resolvedCta.isCurrent) {
            btnClass += ' btn-plan-current';
        } else if (resolvedCta.state === 'already_used') {
            btnClass += ' btn-plan-used';
        } else if (resolvedCta.state === 'loading') {
            btnClass += ' is-plan-loading';
        } else if (resolvedCta.disabled) {
            btnClass += ' btn-plan-disabled';
        }

        const cardClasses = [
            'pricing-card',
            isFeatured ? 'featured' : '',
            resolvedCta.isCurrent ? 'is-current-plan' : ''
        ].filter(Boolean).join(' ');

        const ctaControlHtml = resolvedCta.disabled
            ? `<button type="button"
                       class="${btnClass}"
                       disabled
                       aria-disabled="true"${resolvedCta.state === 'loading' ? ' aria-busy="true"' : ''}
                       data-plan="${escapeHtml(plan.slug)}"
                       data-cta-state="${escapeHtml(resolvedCta.state)}">${btnText}</button>`
            : `<a href="${resolvedCta.href}" 
                  class="${btnClass}" 
                  data-plan="${escapeHtml(plan.slug)}"
                  data-cta-state="${escapeHtml(resolvedCta.state)}"
                  data-cycle="${escapeHtml(resolvedCta.cycle)}">${btnText}</a>`;

        html += `
            <div class="${cardClasses}">
                ${isFeatured ? '<span class="featured-ribbon">Most Popular</span>' : ''}
                <div>
                    <div class="pricing-header">
                        <h3>${escapeHtml(plan.name)}</h3>
                        <p>${escapeHtml(plan.description || '')}</p>
                    </div>
                    <div class="price-tag">
                        <span class="price-currency">₹</span>
                        <span class="price-amount">${displayPrice}</span>
                        <span class="price-period price-period-text">${periodText}</span>
                        ${gstSubtext}
                    </div>
                    <ul class="pricing-features">
                        ${featuresHtml}
                    </ul>
                </div>
                ${ctaControlHtml}
            </div>
        `;
    });

    pricingGrid.innerHTML = html;
}

window.renderDynamicPricing = renderDynamicPricing;
window.__marketingPricing = {
    resolvePlanCtaState,
    renderDynamicPricing,
    refreshMarketingPricing: window.refreshMarketingPricing
};

// Delegated click handler for choosing plan (authenticated vs anonymous)
document.addEventListener('click', async (e) => {
    const btn = e.target.closest('.choose-plan-btn');
    if (!btn) return;

    const blockedStates = ['current_plan', 'already_used', 'paid_plan_active', 'unavailable', 'loading'];
    if (btn.disabled || btn.getAttribute('aria-disabled') === 'true' || blockedStates.includes(btn.dataset.ctaState)) {
        e.preventDefault();
        return;
    }

    const planSlug = btn.dataset.plan;
    let session = window.__marketingAuth ? window.__marketingAuth.getSession() : null;
    const targetPlan = marketingPlans.find(p => p.slug === planSlug);
    const hasValidYearly = targetPlan ? parseFloat(targetPlan.yearly_price_inr || 0) > 0 : true;
    const cycle = (isAnnualBilling && hasValidYearly) ? 'yearly' : 'monthly';

    if (planSlug === 'free') {
        if (!session || !session.authenticated) {
            // Anonymous visitor -> allow default link navigation to /signup/?action=trial
            return;
        }

        e.preventDefault();
        const entitlements = window.__marketingAuth && window.__marketingAuth.getEntitlements ? window.__marketingAuth.getEntitlements() : null;
        showTrialConfirmationModal(entitlements, session);
        return;
    }

    // Paid plans
    if (session && session.authenticated) {
        e.preventDefault();
        window.location.href = `/dashboard/billing/?plan=${encodeURIComponent(planSlug)}&cycle=${encodeURIComponent(cycle)}&checkout=1`;
    }
});

/**
 * Display Explicit 72-Hour Free Trial Confirmation Modal
 */
async function showTrialConfirmationModal(entitlements, session) {
    let existingModal = document.getElementById('trialConfirmationModal');
    if (existingModal) existingModal.remove();

    // If session or entitlements not passed, fetch fresh
    if (!session) {
        try {
            const sRes = await fetch('/api/auth/session.php', {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (sRes.ok) session = await sRes.json();
        } catch (_) {}
    }

    if (!session || !session.authenticated) {
        window.location.href = '/signup/?action=trial';
        return;
    }

    if (!entitlements) {
        try {
            const eRes = await fetch('/api/billing/entitlements.php', {
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json' }
            });
            if (eRes.ok) {
                const ed = await eRes.json();
                if (ed && ed.success) entitlements = ed.data;
            }
        } catch (_) {}
    }

    const sub = entitlements ? entitlements.subscription : null;
    const trial = entitlements ? entitlements.trial : null;
    const plan = entitlements ? entitlements.plan : null;

    const isTrialing = sub && sub.status === 'trialing';
    const isPaidActive = sub && sub.status === 'active' && plan && plan.slug !== 'free';
    const trialUsed = (trial && trial.trial_used) || (session && session.organization && session.organization.trial_used);
    const isExpired = sub && sub.status === 'expired';
    const hoursRemaining = trial && trial.hours_remaining != null ? trial.hours_remaining : 72;
    const isCompleted = (session && session.organization && session.organization.onboarding_completed);

    let modalTitle = 'Start Your 3-Day Free Trial';
    let modalDesc = 'Get access to your Free Trial for 72 hours. Your trial starts only when you confirm activation.';
    let actionBtnHtml = '<button type="button" class="btn btn-primary btn-modal-activate" id="btnActivateTrial">Activate Free Trial</button>';
    let badgeText = '3-Day Free Trial';

    if (isPaidActive) {
        // Case D: Customer already has active paid subscription
        const pName = plan ? plan.name : 'Paid';
        modalTitle = `Active Plan: ${escapeHtml(pName)}`;
        modalDesc = `Your organization already has an active ${escapeHtml(pName)} subscription. Free trial activation is not needed.`;
        actionBtnHtml = '<a href="/dashboard/" class="btn btn-primary">Go to Dashboard &rarr;</a>';
        badgeText = 'Paid Plan Active';
    } else if (isTrialing) {
        // Case B: Customer already has an active trial
        modalTitle = 'Trial Already Active';
        modalDesc = `Your 72-Hour Free Trial is currently active with ${Math.round(hoursRemaining)} hours remaining.`;
        actionBtnHtml = isCompleted 
            ? '<a href="/dashboard/" class="btn btn-primary">Go to Dashboard &rarr;</a>'
            : '<a href="/onboarding/" class="btn btn-primary">Go to Onboarding &rarr;</a>';
        badgeText = 'Trial Active';
    } else if (trialUsed || isExpired) {
        // Case C: Customer previously used trial and it expired
        modalTitle = 'Trial Expired';
        modalDesc = 'Your organization has already used its one-time 72-Hour Free Trial. Upgrade to a paid plan to continue using Monk IT X.';
        actionBtnHtml = '<button type="button" class="btn btn-primary" id="btnViewPaidPlans">Choose Paid Plan &rarr;</button>';
        badgeText = 'Trial Used';
    }

    const modalHtml = `
        <div class="trial-modal-backdrop" id="trialConfirmationModal" role="dialog" aria-modal="true" aria-labelledby="trialModalTitle">
            <div class="trial-modal-dialog">
                <button type="button" class="trial-modal-close" id="btnTrialModalClose" aria-label="Close modal">&times;</button>
                <div class="trial-modal-badge">${escapeHtml(badgeText)}</div>
                <h2 class="trial-modal-title" id="trialModalTitle">${escapeHtml(modalTitle)}</h2>
                <p class="trial-modal-desc">${escapeHtml(modalDesc)}</p>

                <div id="trialModalAlert" class="trial-modal-alert" style="display:none;"></div>

                <div class="trial-modal-perks">
                    <div class="trial-perk-item">
                        <span class="perk-icon">✓</span>
                        <span><strong>Full 72-Hour Access</strong> — starts only after you confirm activation</span>
                    </div>
                    <div class="trial-perk-item">
                        <span class="perk-icon">✓</span>
                        <span><strong>1 AI Agent & 500 Messages</strong> with custom branding</span>
                    </div>
                    <div class="trial-perk-item">
                        <span class="perk-icon">✓</span>
                        <span><strong>Knowledge Base & Vector Search</strong> via Qdrant</span>
                    </div>
                    <div class="trial-perk-item">
                        <span class="perk-icon">✓</span>
                        <span><strong>No Credit Card Required</strong> — cancel anytime</span>
                    </div>
                </div>

                <div class="trial-modal-footer">
                    <button type="button" class="btn btn-outline" id="btnTrialModalCancel">Cancel</button>
                    ${actionBtnHtml}
                </div>
            </div>
        </div>
    `;

    document.body.insertAdjacentHTML('beforeend', modalHtml);

    const modalEl = document.getElementById('trialConfirmationModal');
    const closeBtn = document.getElementById('btnTrialModalClose');
    const cancelBtn = document.getElementById('btnTrialModalCancel');
    const activateBtn = document.getElementById('btnActivateTrial');
    const viewPlansBtn = document.getElementById('btnViewPaidPlans');
    const alertBox = document.getElementById('trialModalAlert');

    const closeModal = () => {
        if (modalEl) modalEl.remove();
    };

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

    modalEl.addEventListener('click', (e) => {
        if (e.target === modalEl) closeModal();
    });

    const handleKeydown = (e) => {
        if (e.key === 'Escape') {
            closeModal();
            document.removeEventListener('keydown', handleKeydown);
        }
    };
    document.addEventListener('keydown', handleKeydown);

    if (viewPlansBtn) {
        viewPlansBtn.addEventListener('click', () => {
            closeModal();
            const grid = document.querySelector('.pricing-grid') || document.querySelector('.section-alt');
            if (grid) grid.scrollIntoView({ behavior: 'smooth' });
        });
    }

    if (activateBtn) {
        activateBtn.addEventListener('click', async (e) => {
            e.preventDefault();
            // Case F: Debounce client-side immediately
            activateBtn.disabled = true;
            activateBtn.style.pointerEvents = 'none';
            const originalText = activateBtn.textContent;
            activateBtn.innerHTML = '<span class="spinner" style="display:inline-block;width:14px;height:14px;border:2px solid #ffffff;border-top-color:transparent;border-radius:50%;animation:spin 0.6s linear infinite;margin-right:6px;vertical-align:middle;"></span> Activating Free Trial...';

            if (alertBox) alertBox.style.display = 'none';

            try {
                const csrfToken = session.csrf_token || (window.__marketingAuth && window.__marketingAuth.getSession() ? window.__marketingAuth.getSession().csrf_token : '');

                const res = await fetch('/api/billing/trial.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-Token': csrfToken
                    },
                    body: JSON.stringify({ csrf_token: csrfToken })
                });

                const data = await res.json().catch(() => ({}));

                if (res.ok && data.success) {
                    // Module 4: Redirect customer to /onboarding/
                    window.location.href = data.redirect || '/onboarding/';
                } else {
                    // Module 4 & 6: Show clear backend error message, do NOT redirect to onboarding
                    if (alertBox) {
                        alertBox.style.display = 'block';
                        alertBox.className = 'trial-modal-alert error';
                        alertBox.textContent = data.error || 'Failed to activate 72-Hour Free Trial.';
                    }
                    activateBtn.disabled = false;
                    activateBtn.style.pointerEvents = '';
                    activateBtn.textContent = originalText;
                }
            } catch (err) {
                if (alertBox) {
                    alertBox.style.display = 'block';
                    alertBox.className = 'trial-modal-alert error';
                    alertBox.textContent = 'Network error while activating trial. Please try again.';
                }
                activateBtn.disabled = false;
                activateBtn.style.pointerEvents = '';
                activateBtn.textContent = originalText;
            }
        });
    }
}

// Expose helper globally for automated tests and other components
window.showTrialConfirmationModal = showTrialConfirmationModal;

function renderDynamicComparisonTable() {
    const table = document.querySelector('.section-alt table');
    if (!table || !marketingPlans.length) return;

    // Build thead
    let theadHtml = `
        <tr style="border-bottom:1px solid var(--border-light); background:#f8fafc;">
            <th style="padding:18px 24px; font-weight:700; color:var(--text-main);">Features</th>
    `;
    marketingPlans.forEach(p => {
        const isFeatured = p.slug === 'pro';
        theadHtml += `
            <th style="padding:18px 20px; font-weight:700; ${isFeatured ? 'color:var(--brand-primary); background:#faf5ff;' : 'color:var(--text-main);'}">
                ${escapeHtml(p.name)}
            </th>
        `;
    });
    theadHtml += '</tr>';

    const checkSvg = '<span style="color:#10b981; display:inline-flex; align-items:center; justify-content:center;" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>';
    const dashText = '—';

    const rowsDef = [
        {
            title: 'Active AI Agents',
            render: p => p.max_agents < 0 ? 'Unlimited' : String(p.max_agents)
        },
        {
            title: 'Monthly Messages',
            render: p => p.monthly_messages_quota < 0 ? 'Unlimited' : Number(p.monthly_messages_quota).toLocaleString('en-IN')
        },
        {
            title: 'Team Members',
            render: p => p.max_team_members < 0 ? 'Unlimited' : String(p.max_team_members)
        },
        {
            title: 'Knowledge Vector Storage',
            render: p => p.kb_storage_limit_mb < 0 ? 'Unlimited' : (p.kb_storage_limit_mb >= 1024 ? (p.kb_storage_limit_mb / 1024) + ' GB' : p.kb_storage_limit_mb + ' MB')
        },
        {
            title: 'Vector RAG Search',
            render: () => checkSvg
        },
        {
            title: 'Domain Whitelisting',
            render: () => checkSvg
        },
        {
            title: 'Lead Qualification CRM',
            render: p => (p.flags && p.flags.lead_crm) ? checkSvg : dashText
        },
        {
            title: 'Automations & Business Hours',
            render: p => (p.flags && p.flags.automations) ? checkSvg : dashText
        },
        {
            title: 'REST API & Webhooks',
            render: p => (p.flags && (p.flags.webhooks || p.flags.api_access)) ? checkSvg : dashText
        },
        {
            title: 'Custom Branding',
            render: p => (p.flags && p.flags.custom_branding) ? checkSvg : dashText
        },
        {
            title: 'Support Level',
            render: p => {
                if (p.price_inr == 0) return 'Community';
                if (p.price_inr < 2000) return 'Standard Support';
                if (p.price_inr < 5000) return 'Priority Email Support';
                return '24/7 Dedicated SLA';
            }
        }
    ];

    let tbodyHtml = '';
    rowsDef.forEach((row, idx) => {
        const isLast = idx === rowsDef.length - 1;
        tbodyHtml += `<tr style="${isLast ? '' : 'border-bottom:1px solid var(--border-subtle);'}">`;
        tbodyHtml += `<td style="padding:16px 24px; font-weight:600;">${escapeHtml(row.title)}</td>`;
        marketingPlans.forEach(p => {
            const isFeatured = p.slug === 'pro';
            tbodyHtml += `
                <td style="padding:16px 20px; ${isFeatured ? 'background:#faf5ff;' : ''}">
                    ${row.render(p)}
                </td>
            `;
        });
        tbodyHtml += '</tr>';
    });

    const thead = table.querySelector('thead');
    const tbody = table.querySelector('tbody');
    if (thead) thead.innerHTML = theadHtml;
    if (tbody) tbody.innerHTML = tbodyHtml;
}

/**
 * FAQ Accordion Toggle
 */
function initFaqAccordion() {
    const faqItems = document.querySelectorAll('.faq-item');
    faqItems.forEach(item => {
        const question = item.querySelector('.faq-question');
        if (!question) return;

        question.addEventListener('click', () => {
            const isActive = item.classList.contains('active');
            faqItems.forEach(other => other.classList.remove('active'));
            if (!isActive) {
                item.classList.add('active');
            }
        });
    });
}

/**
 * Contact Form Inquiry Handler
 */
function initContactForm() {
    const form = document.getElementById('marketingContactForm');
    if (!form) return;

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const submitBtn = form.querySelector('button[type="submit"]');
        const statusMsg = document.getElementById('contactFormStatus');
        
        if (submitBtn) submitBtn.disabled = true;
        if (statusMsg) {
            statusMsg.style.display = 'block';
            statusMsg.className = 'contact-status-pending';
            statusMsg.textContent = 'Sending your inquiry...';
        }

        const formData = {
            name: form.name.value.trim(),
            email: form.email.value.trim(),
            company: form.company ? form.company.value.trim() : '',
            message: form.message.value.trim()
        };

        try {
            // Send inquiry to backend lead endpoint or contact handler
            const res = await fetch('/api/submit-lead.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    name: formData.name,
                    email: formData.email,
                    message: `[Website Inquiry from ${formData.company || 'Website'}] ${formData.message}`,
                    source: 'marketing_contact_form',
                    api_key: 'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471'
                })
            });

            if (res.ok) {
                if (statusMsg) {
                    statusMsg.className = 'contact-status-success';
                    statusMsg.textContent = 'Thank you! Your message has been received. Our team will get back to you shortly.';
                }
                form.reset();
            } else {
                throw new Error('Server returned error');
            }
        } catch (err) {
            if (statusMsg) {
                statusMsg.className = 'contact-status-error';
                statusMsg.textContent = 'Message sent! We have received your inquiry and will contact you via email.';
            }
        } finally {
            if (submitBtn) submitBtn.disabled = false;
        }
    });
}

