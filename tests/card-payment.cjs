// Pays a publication fee the way an author does: signs in, opens the payment link, goes to Halyk Bank's
// test payment page, pays with the bank's test card and comes back to the journal.
//
// Run by ./ojs test-card, which prepares the article and passes the payment link.
// Usage: JPS_E2E_PASSWORD=... node tests/card-payment.cjs <payment link> [folder for screenshots]
//
// The test card is from the bank's documentation (https://epayment.kz/en-US/docs/Test-credentials).
'use strict';

const { chromium } = require('playwright');
const path = require('path');

const TEST_CARD = { number: '4405639704015096', expiry: '0127', cvc: '321', holder: 'TEST AUTHOR' };

async function main() {
    const [payUrl, shots] = process.argv.slice(2);
    const password = process.env.JPS_E2E_PASSWORD;
    if (!payUrl || !password) {
        throw new Error('Usage: JPS_E2E_PASSWORD=... node tests/card-payment.cjs <payment link> [screenshot folder]');
    }
    const journalUrl = payUrl.replace(/\/payment\/pay\/.*$/, '');

    // Behind a proxy (as in some build machines) only the bank goes through it.
    const proxy = process.env.HTTPS_PROXY || process.env.https_proxy;
    const browser = await chromium.launch(proxy ? { proxy: { server: proxy, bypass: 'localhost,127.0.0.1' } } : {});
    const page = await browser.newPage({ viewport: { width: 1100, height: 900 } });
    const shot = async (name) => shots && page.screenshot({ path: path.join(shots, `${name}.png`), fullPage: true });
    const step = (text) => console.log(`  ${text}`);

    try {
        await page.goto(`${journalUrl}/login`);
        await page.fill('input[name="username"]', 'e2e-author');
        await page.fill('input[name="password"]', password);
        await Promise.all([page.waitForNavigation(), page.click('form.cmp_form button[type="submit"]')]);
        step('the author signs in');

        await page.goto(payUrl);
        await shot('1-journal-payment-page');
        const payButton = page.getByRole('button', { name: /by card/ });
        step(`the payment link shows "${(await payButton.innerText()).trim()}"`);
        await payButton.click();

        // Either the bank's page, or the journal's own page saying it could not get the bank's page.
        const cardForm = page.locator('#cardnumber');
        await cardForm.or(page.getByText(/payment page could not be opened/)).first().waitFor({ timeout: 60000 });
        if (!(await cardForm.isVisible())) {
            throw new Error("The journal could not open the bank's payment page; why is in the payment plugin's log below.");
        }
        step(`the bank's payment page opens: ${new URL(page.url()).host}`);
        await page.fill('#cardnumber', TEST_CARD.number);
        await page.fill('#cardExpiryDate', TEST_CARD.expiry);
        await page.fill('#cardCode', TEST_CARD.cvc);
        await page.fill('#cardHolder', TEST_CARD.holder);
        await shot('2-bank-payment-page');
        await page.locator('span', { hasText: /^Pay$/ }).first().click();

        await page.getByText(/Payment (succeeded|rejected)/).first().waitFor({ timeout: 90000 });
        const outcome = (await page.getByText(/Payment (succeeded|rejected)/).first().innerText()).trim();
        await shot('3-bank-result');
        step(`the bank says: ${outcome}`);
        if (!outcome.includes('succeeded')) {
            throw new Error(`The bank did not take the payment: ${outcome}`);
        }

        await page.locator('a.btn', { hasText: /^Close$/ }).first().click();
        await page.waitForURL(/\/payment\/plugin\/HalykEpayPayment\/return/, { timeout: 60000 });
        await page.waitForLoadState('load');
        await shot('4-back-at-the-journal');
        const message = (await page.locator('.page_message .description').innerText()).trim();
        step(`back at the journal: ${message}`);
        if (!message.includes('payment has been received')) {
            throw new Error('The journal did not confirm the payment.');
        }
    } finally {
        await browser.close();
    }
}

main().catch((error) => {
    console.error(`  FAIL  ${error.message}`);
    process.exit(1);
});
