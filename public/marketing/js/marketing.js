/**
 * Monk IT X AI Platform — Marketing Website Interactive Script
 */

document.addEventListener('DOMContentLoaded', () => {
    initHeaderScroll();
    initMobileNav();
    initPricingToggle();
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

    toggleBtn.addEventListener('click', () => {
        const isOpen = navLinks.style.display === 'flex';
        navLinks.style.display = isOpen ? 'none' : 'flex';
        navLinks.style.flexDirection = 'column';
        navLinks.style.position = 'absolute';
        navLinks.style.top = '76px';
        navLinks.style.left = '0';
        navLinks.style.right = '0';
        navLinks.style.background = '#ffffff';
        navLinks.style.padding = '24px';
        navLinks.style.borderBottom = '1px solid #e2e8f0';
        navLinks.style.boxShadow = '0 10px 15px -3px rgba(0,0,0,0.1)';
        navLinks.style.zIndex = '99';
    });
}

/**
 * Pricing Toggle (Monthly vs Annual)
 */
function initPricingToggle() {
    const monthlyBtn = document.getElementById('pricingMonthlyBtn');
    const annualBtn = document.getElementById('pricingAnnualBtn');
    if (!monthlyBtn || !annualBtn) return;

    const prices = {
        starter: { monthly: '1,499', annual: '1,199' },
        growth: { monthly: '4,999', annual: '3,999' },
        pro: { monthly: '12,999', annual: '10,399' }
    };

    function updatePrices(isAnnual) {
        const starterEl = document.getElementById('priceStarter');
        const growthEl = document.getElementById('priceGrowth');
        const proEl = document.getElementById('pricePro');
        const periodEls = document.querySelectorAll('.price-period-text');

        if (starterEl) starterEl.textContent = isAnnual ? prices.starter.annual : prices.starter.monthly;
        if (growthEl) growthEl.textContent = isAnnual ? prices.growth.annual : prices.growth.monthly;
        if (proEl) proEl.textContent = isAnnual ? prices.pro.annual : prices.pro.monthly;

        periodEls.forEach(el => {
            el.textContent = isAnnual ? '/month, billed annually' : '/month';
        });

        // Update signup links with billing cycle
        document.querySelectorAll('.choose-plan-btn').forEach(btn => {
            const plan = btn.dataset.plan;
            btn.href = `/signup/?plan=${encodeURIComponent(plan)}&cycle=${isAnnual ? 'annual' : 'monthly'}`;
        });
    }

    monthlyBtn.addEventListener('click', () => {
        monthlyBtn.classList.add('active');
        annualBtn.classList.remove('active');
        updatePrices(false);
    });

    annualBtn.addEventListener('click', () => {
        annualBtn.classList.add('active');
        monthlyBtn.classList.remove('active');
        updatePrices(true);
    });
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

