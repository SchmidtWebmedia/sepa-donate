(function () {
    'use strict';

    const pageMessages = new Map(Object.entries(JSON.parse(
        document.getElementById('sepa-donate-messages')?.textContent || '{}'
    )));

    document.querySelectorAll('[data-sepa-donation-form]').forEach(function (donationForm) {
        const amountBtns = donationForm.querySelectorAll('[data-sepa-amount]');
        const amountInput = donationForm.querySelector('[data-sepa-custom-amount]');
        const submitBtn = donationForm.querySelector('[data-sepa-submit]');
        const result = donationForm.querySelector('[data-sepa-result]');
        const qrImg = donationForm.querySelector('[data-sepa-qr-code]');
        const purposeEl = donationForm.querySelector('[data-sepa-result-purpose]');
        const amountEl = donationForm.querySelector('[data-sepa-result-amount]');
        const confirmationEl = donationForm.querySelector('[data-sepa-confirmation]');
        const donationReceiptCheck = donationForm.querySelector('[data-sepa-receipt-toggle]');
        const addressBlock = donationForm.querySelector('[data-sepa-receipt-address]');
        const formToken = donationForm.querySelector('[name="formToken"]');
        const endpoint = donationForm.dataset.sepaEndpoint;

        const emailBlock = donationForm.querySelector('[data-sepa-email-field]');
        const email = emailBlock?.querySelector('input');
        const errorRegion = donationForm.querySelector('[data-sepa-error]') || document.createElement('p');
        if (!errorRegion.isConnected) {
            errorRegion.setAttribute('role', 'alert');
            donationForm.append(errorRegion);
        }
        const messages = new Map(pageMessages);
        donationForm.querySelectorAll('[data-sepa-message]').forEach((element) => {
            messages.set(element.dataset.sepaMessage, element.textContent);
        });
        const showError = (code) => {
            errorRegion.textContent = messages.get(code) || messages.get('generic') || '';
        };

        if (!amountInput || !submitBtn || !result || !qrImg || !purposeEl || !amountEl || !confirmationEl || !formToken || !endpoint) {
            showError('template_invalid');
            return;
        }

        let currentAmount = '';
        let working = false;
        let completed = false;

        function setAmount(amount) {
            currentAmount = amount;
            submitBtn.disabled = working || completed || !(Number(currentAmount) > 0);
        }

        function formatAmount(amount) {
            return Number(amount).toLocaleString(document.documentElement.lang || undefined, {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            }) + '\u00a0€';
        }

        donationForm.querySelectorAll('[data-sepa-copy]').forEach(function (el) {
            el.setAttribute('role', 'button');
            el.setAttribute('tabindex', '0');

            const copy = async function () {
                const text = el.textContent.trim();
                try {
                    await navigator.clipboard.writeText(text);
                    el.classList.add('is-copied');
                    setTimeout(function () { el.classList.remove('is-copied'); }, 1200);
                } catch {
                    showError('copy_failed');
                }
            };

            el.addEventListener('click', copy);
            el.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    copy();
                }
            });
        });

        amountBtns.forEach(function (btn) {
            btn.addEventListener('click', function () {
                amountBtns.forEach(function (button) { button.classList.remove('is-active'); });
                btn.classList.add('is-active');
                amountInput.value = '';
                setAmount(btn.dataset.sepaAmount);
            });
        });

        amountInput.addEventListener('input', function () {
            amountBtns.forEach(function (button) { button.classList.remove('is-active'); });
            setAmount(amountInput.value.startsWith('.') ? '0' + amountInput.value : amountInput.value);
        });

        const addressInputs = Array.from(addressBlock?.querySelectorAll('input[name^="address["]') || []);
        function updateContactFields() {
            const receipt = Boolean(donationReceiptCheck?.checked);
            addressBlock?.classList.toggle('is-visible', receipt);
            addressBlock?.setAttribute('aria-hidden', String(!receipt));
            addressInputs.forEach((input) => {
                input.disabled = !receipt;
                input.required = receipt;
            });
            if (email) {
                emailBlock.hidden = emailBlock.dataset.sepaEmailField === 'receipt' && !receipt;
                email.disabled = emailBlock.hidden;
                email.required = receipt || emailBlock.dataset.sepaEmailField === 'required';
            }
        }
        donationReceiptCheck?.addEventListener('change', updateContactFields);
        updateContactFields();

        submitBtn.addEventListener('click', function () {
            if (working || completed) return;
            errorRegion.textContent = '';
            const formData = new FormData();
            formData.append('amount', currentAmount);
            formData.append('formToken', formToken.value);
            formData.append('company', donationForm.querySelector('[name="company"]')?.value || '');

            if (amountInput.value && (!amountInput.checkValidity() || !/^\d{1,9}(?:\.\d{1,2})?$/.test(currentAmount))) {
                showError('amount_invalid');
                amountInput.focus();
                return;
            }
            if (donationReceiptCheck?.checked) formData.append('withReceipt', '1');
            for (const input of [...addressInputs, email].filter((field) => field && !field.disabled)) {
                input.removeAttribute('aria-invalid');
                if (!input.checkValidity() || (input.required && input.value.trim() === '')) {
                    const isEmail = input === email || input.name === 'address[email]';
                    const code = isEmail
                        ? (input.value.trim() ? 'email_invalid' : 'email_required')
                        : 'address_invalid';
                    showError(code);
                    input.setAttribute('aria-invalid', 'true');
                    input.focus();
                    return;
                }
                formData.append(input.name, input.value);
            }

            working = true;
            setAmount(currentAmount);
            submitBtn.classList.add('is-loading');

            fetch(endpoint, {
                method: 'POST',
                body: formData,
            })
                .then(async function (response) {
                    const data = await response.json();
                    if (!response.ok) {
                        showError(data.error);
                        return;
                    }
                    completed = true;
                    qrImg.src = 'data:image/svg+xml;base64,' + data.qrCode;
                    purposeEl.textContent = data.purpose;
                    for (const field of ['recipient', 'iban']) {
                        const value = donationForm.querySelector('[data-sepa-result-' + field + ']');
                        if (value) value.textContent = data[field];
                    }
                    amountEl.textContent = formatAmount(data.amount);
                    confirmationEl.textContent = messages.get('prepared') || '';

                    result.classList.add('is-visible');
                    result.setAttribute('aria-hidden', 'false');
                    result.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                })
                .catch(function () {
                    showError('generic');
                })
                .finally(() => {
                    working = false;
                    setAmount(currentAmount);
                    submitBtn.classList.remove('is-loading');
                });
        });
    });
}());
