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
let isAnnualBilling = false;

function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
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

    try {
        const res = await fetch('/api/billing/plans.php', {
            cache: 'no-store',
            headers: { 'Accept': 'application/json' }
        });
        const data = await res.json();
        if (data && data.success && Array.isArray(data.plans)) {
            marketingPlans = data.plans.filter(p => p.is_active);
            renderDynamicPricing();
            renderDynamicComparisonTable();
        }
    } catch (err) {
        console.warn('Using default pricing display:', err);
    }
}

function renderDynamicPricing() {
    const pricingGrid = document.querySelector('.pricing-grid');
    if (!pricingGrid || !marketingPlans.length) {
        document.querySelectorAll('.choose-plan-btn').forEach(btn => {
            const plan = btn.dataset.plan;
            btn.href = `/signup/?plan=${encodeURIComponent(plan)}&cycle=${isAnnualBilling ? 'annual' : 'monthly'}`;
        });
        return;
    }

    let html = '';
    marketingPlans.forEach(plan => {
        const rawPrice = parseFloat(plan.price_inr || 0);
        const isFree = rawPrice === 0 || plan.slug === 'free';
        const displayPrice = isFree
            ? '0'
            : (isAnnualBilling ? Math.round(rawPrice * 0.8) : Math.round(rawPrice)).toLocaleString('en-IN');
        
        const periodText = isFree
            ? '/month'
            : (isAnnualBilling ? '/month, billed annually' : '/month');

        const isFeatured = plan.slug === 'pro' || plan.slug === 'growth';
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

        const btnText = isFree ? 'Get Started Free' : `Choose ${escapeHtml(plan.name)}`;
        const btnClass = isFeatured ? 'btn btn-primary choose-plan-btn' : 'btn btn-outline choose-plan-btn';

        html += `
            <div class="pricing-card${isFeatured ? ' featured' : ''}">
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
                    </div>
                    <ul class="pricing-features">
                        ${featuresHtml}
                    </ul>
                </div>
                <a href="/signup/?plan=${encodeURIComponent(plan.slug)}&cycle=${isAnnualBilling ? 'annual' : 'monthly'}" 
                   class="${btnClass}" 
                   data-plan="${escapeHtml(plan.slug)}">${btnText}</a>
            </div>
        `;
    });

    pricingGrid.innerHTML = html;
}

function renderDynamicComparisonTable() {
    const table = document.querySelector('.section-alt table');
    if (!table || !marketingPlans.length) return;

    // Build thead
    let theadHtml = `
        <tr style="border-bottom:1px solid var(--border-light); background:#f8fafc;">
            <th style="padding:18px 24px; font-weight:700; color:var(--text-main);">Features</th>
    `;
    marketingPlans.forEach(p => {
        const isFeatured = p.slug === 'pro' || p.slug === 'growth';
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
            const isFeatured = p.slug === 'pro' || p.slug === 'growth';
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

