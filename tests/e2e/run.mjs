import assert from "node:assert/strict";
import fs from "node:fs";
import { chromium } from "playwright-core";

// End-to-end browser tests against docker-compose.test.yaml (fake Discord + Twitch + basal-serve).
// Checks public routes, security headers, CSRF enforcement, full logged-in Discord and Twitch flows,
// live message checking, wrong-decision feedback, failure states (missing perms, revoked token,
// unreachable API), and 0 px horizontal overflow at 320 px (EN & PL).

const BASE_URL = (process.env.E2E_BASE_URL || "http://127.0.0.1:18080").replace(/\/$/, "");
const FAKE_API_URL = (process.env.E2E_FAKE_API_URL || "http://127.0.0.1:18081").replace(/\/$/, "");
const DESKTOP = { width: 1280, height: 800 };
const MOBILE = { width: 320, height: 700 };

async function setFakeState(patch) {
    const res = await fetch(`${FAKE_API_URL}/__control`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(patch),
    });
    assert.equal(res.status, 200, `fake-server /__control returned HTTP ${res.status}`);
}

function findBrowserExecutable() {
    if (process.env.PLAYWRIGHT_EXECUTABLE_PATH) {
        return process.env.PLAYWRIGHT_EXECUTABLE_PATH;
    }

    const candidates = [
        "/usr/bin/google-chrome",
        "/usr/bin/google-chrome-stable",
        "/usr/bin/chromium",
        "/usr/bin/chromium-browser",
        "C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe",
        "C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe",
        "C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe",
        "C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe",
    ];

    return candidates.find((p) => fs.existsSync(p)) || undefined;
}

let passed = 0;
let failed = 0;

async function test(name, fn) {
    try {
        await fn();
        passed++;
        console.log(`  PASS  ${name}`);
    } catch (error) {
        failed++;
        console.error(`  FAIL  ${name}`);
        console.error(`        ${error.message}`);
    }
}

async function assertNoOverflow(page, urlPath, label) {
    await page.setViewportSize(MOBILE);
    if (urlPath !== null) {
        const res = await page.goto(`${BASE_URL}${urlPath}`, { waitUntil: "domcontentloaded" });
        assert.ok(res && res.status() < 500, `${label}: HTTP ${res?.status()}`);
    }
    await page.waitForTimeout(150);

    const metrics = await page.evaluate(() => {
        const doc = document.documentElement;
        const delta = doc.scrollWidth - doc.clientWidth;
        const offenders = [];

        if (delta > 1) {
            for (const el of document.querySelectorAll("body *")) {
                const rect = el.getBoundingClientRect();
                if (rect.width > 0 && rect.right > doc.clientWidth + 1) {
                    const cls = typeof el.className === "string" ? el.className.trim() : "";
                    offenders.push(`${el.tagName.toLowerCase()}${cls ? "." + cls.split(/\s+/).join(".") : ""} (right=${Math.round(rect.right)} > ${doc.clientWidth})`);
                    if (offenders.length >= 5) break;
                }
            }
        }

        return { clientWidth: doc.clientWidth, scrollWidth: doc.scrollWidth, delta, offenders };
    });

    assert.ok(
        metrics.delta <= 1,
        `${label}: horizontal overflow at 320px (scrollWidth=${metrics.scrollWidth} > clientWidth=${metrics.clientWidth}; offenders: ${metrics.offenders.join(", ")})`,
    );
}

const executablePath = findBrowserExecutable();
const browser = await chromium.launch({
    executablePath,
    headless: true,
    args: ["--no-sandbox", "--disable-dev-shm-usage"],
});

try {
    const context = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
    const page = await context.newPage();

    console.log(`Running ChatWarden E2E suite against ${BASE_URL}`);

    await test("public routes return 200 with security headers and meta tags", async () => {
        for (const route of ["/", "/help", "/status", "/privacy", "/terms", "/login"]) {
            const response = await page.goto(`${BASE_URL}${route}`, { waitUntil: "domcontentloaded" });
            assert.equal(response.status(), 200, `${route} expected 200`);
            const headers = response.headers();
            assert.ok(headers["content-security-policy"]?.includes("script-src 'self'"), `${route} missing strict CSP`);
            assert.equal(headers["x-frame-options"], "DENY", `${route} missing X-Frame-Options`);
            assert.equal(headers["x-content-type-options"], "nosniff", `${route} missing nosniff`);

            const hasMeta = await page.evaluate(() => Boolean(
                document.querySelector('meta[name="description"]')?.getAttribute("content")
                && document.querySelector('meta[property="og:title"]')?.getAttribute("content"),
            ));
            assert.equal(hasMeta, true, `${route} missing meta description or og:title`);

            if (route === "/status") {
                const smtpRow = page.locator('.status-item.is-ok:has-text("Email summaries (SMTP)")');
                assert.equal(await smtpRow.count(), 1, "/status should report configured SMTP server as available");
            }
        }
    });

    await test("unknown routes return styled 404 and unauthenticated /app redirects to /login", async () => {
        const missing = await page.goto(`${BASE_URL}/does-not-exist`, { waitUntil: "domcontentloaded" });
        assert.equal(missing.status(), 404);
        assert.equal(await page.locator(".error-box .error-code").textContent(), "404");

        await page.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
        assert.equal(new URL(page.url()).pathname, "/login");
        assert.equal(await page.locator(".login-error").count(), 0);
    });

    await test("login error query banners render cleanly for expired and revoked sessions", async () => {
        await page.goto(`${BASE_URL}/login?error=expired`, { waitUntil: "domcontentloaded" });
        assert.ok((await page.locator(".login-error").textContent()).includes("expired"));

        await page.goto(`${BASE_URL}/login?error=revoked`, { waitUntil: "domcontentloaded" });
        assert.ok((await page.locator(".login-error").textContent()).includes("revoked"));
    });

    await test("public pages have 0 px horizontal overflow at 320 px and no models overlap", async () => {
        for (const route of ["/", "/help", "/status", "/privacy", "/terms", "/login", "/does-not-exist"]) {
            await assertNoOverflow(page, route, `public ${route}`);
        }

        await page.goto(`${BASE_URL}/`, { waitUntil: "domcontentloaded" });
        await page.waitForTimeout(150);
        const overlaps = await page.evaluate(() => {
            const center = document.querySelector(".models-display--center")?.getBoundingClientRect();
            if (!center) return true;
            for (const item of document.querySelectorAll(".models-orbit-item")) {
                const r = item.getBoundingClientRect();
                const hit = !(r.right <= center.left || r.left >= center.right || r.bottom <= center.top || r.top >= center.bottom);
                if (hit) return true;
            }
            return false;
        });
        assert.equal(overlaps, false, "models cards must not overlap center logo at 320 px");
        await page.setViewportSize(DESKTOP);
    });

    await test("Discord OAuth login flow signs in and opens Test Guild Overview", async () => {
        await page.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
        await Promise.all([
            page.waitForURL("**/app/servers"),
            page.click('a[href="/auth/discord"]'),
        ]);

        assert.ok((await page.locator(".servers-card--name").first().textContent()).includes("Test Guild"));
        await Promise.all([
            page.waitForURL("**/app"),
            page.click(".servers-card--manage"),
        ]);

        assert.equal(await page.locator(".overview-radar--svg").count(), 1);
        assert.equal(await page.locator(".overview-chart--bars").count(), 1);
        assert.ok((await page.locator(".overview-card.is-status").textContent()).includes("Connected"));
        assert.ok((await page.locator(".overview-author--name").first().textContent()).includes("ChatterOne"));
    });

    await test("POST without valid CSRF token is rejected with 403", async () => {
        const status = await page.evaluate(async () => {
            const res = await fetch("/app/manage", {
                method: "POST",
                headers: { "Content-Type": "application/x-www-form-urlencoded" },
                body: "server=300000000000000003&csrf=invalid-token",
            });
            return res.status;
        });
        assert.equal(status, 403);
    });

    await test("Channels tab manages slots, pause/resume, model/language, and exemptions", async () => {
        await page.goto(`${BASE_URL}/app/channels`, { waitUntil: "domcontentloaded" });
        assert.equal(await page.locator(".channels-warning").count(), 0, "no missing-permission warning when bot has all perms");

        // Connect slot 2 (#off-topic)
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.click('form[action="/app/channels/connect"] button[type="submit"]'),
        ]);
        assert.equal(await page.locator('.panel-card:not(.is-free):not(.exemptions)').count(), 2);

        // Pause and resume first channel
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.locator('form[action="/app/channels/status"] button[type="submit"]').first().click(),
        ]);
        assert.ok((await page.locator(".panel-card--status").first().textContent()).includes("Paused"));

        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.locator('form[action="/app/channels/status"] button[type="submit"]').first().click(),
        ]);
        assert.ok((await page.locator(".panel-card--status").first().textContent()).includes("Moderated"));

        // Add Moderator exempt role
        await page.click(".exemptions-picker--open");
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.locator('.exemptions-picker--choice:has-text("Moderator")').click(),
        ]);
        assert.equal(await page.locator('.exemptions-role--name:has-text("Moderator")').count(), 1);
    });

    await test("Limits tab saves escalation/timeout settings and checks a live message via fake basal-serve", async () => {
        await page.goto(`${BASE_URL}/app/limits`, { waitUntil: "domcontentloaded" });

        const firstForm = page.locator('form[action="/app/limits/rules"]').first();
        // Newly connected slot 2 inherits defaults: scam=off
        const secondForm = page.locator('form[action="/app/limits/rules"]').nth(1);
        assert.equal(await secondForm.locator('input[name="rules[scam][level]"][value="off"]').isChecked(), true);

        await firstForm.locator('input[name="rules[scam][level]"][value="balanced"]').check({ force: true });
        await firstForm.locator('input[name="escalationAfter"][value="3"]').check({ force: true });
        await firstForm.locator('input[name="escalationWindowMinutes"][value="60"]').check({ force: true });
        await firstForm.locator('input[name="timeoutSeconds"][value="300"]').check({ force: true });
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            firstForm.locator('button[type="submit"]').click(),
        ]);

        const reloadedForm = page.locator('form[action="/app/limits/rules"]').first();
        assert.equal(await reloadedForm.locator('input[name="rules[scam][level]"][value="balanced"]').isChecked(), true);
        assert.equal(await reloadedForm.locator('input[name="escalationAfter"][value="3"]').isChecked(), true);
        assert.equal(await reloadedForm.locator('input[name="timeoutSeconds"][value="300"]').isChecked(), true);

        // Open Check a message popup and test a message containing "badword" and "free nitro"
        await page.click(".limits-check--trigger");
        await page.waitForSelector("#message-check-dialog[open]");
        await page.fill(".message-check--text", "This has a badword and free nitro in it");
        await page.click(".message-check--submit");
        await page.waitForSelector(".message-check--result:not([hidden])");

        const tableText = await page.locator(".message-check--table").textContent();
        assert.ok(tableText.includes("94%"), `expected 94% profanity score, got: ${tableText}`);
        assert.ok(tableText.includes("92%"), `expected 92% scam score, got: ${tableText}`);
        assert.ok(tableText.includes("Spam & scams"), `expected Spam & scams row in check table, got: ${tableText}`);
        await page.click(".message-check--close");
    });

    await test("Logs tab filters, marks wrong decision, updates top offenders, and serves permalinks", async () => {
        await page.goto(`${BASE_URL}/app/logs`, { waitUntil: "domcontentloaded" });
        assert.equal(await page.locator(".logs-event").count(), 3);

        // Filter by timeout action
        await page.selectOption('.logs-filters select[name="action"]', "timeout");
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.click('.logs-filters button[type="submit"]'),
        ]);
        assert.equal(await page.locator(".logs-event").count(), 1);

        // Clear filters and mark GamerTwo's flagged event as a wrong decision
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.click(".logs-filters a.panel-button"),
        ]);
        const targetRow = page.locator('.logs-event:has-text("this boss killed me again")');
        await targetRow.locator("summary").click();
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            targetRow.locator(".logs-event--feedback-btn").click(),
        ]);
        assert.equal(await page.locator(".logs-event--wrong-badge").count(), 1);

        // Filter by marked wrong
        await page.selectOption('.logs-filters select[name="wrong"]', "1");
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.click('.logs-filters button[type="submit"]'),
        ]);
        assert.equal(await page.locator(".logs-event").count(), 1);

        // Open event permalink & verify nonexistent event returns 404
        await page.locator(".logs-event summary").first().click();
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.locator(".logs-event--open").first().click(),
        ]);
        assert.ok(new URL(page.url()).pathname.startsWith("/app/logs/"));
        assert.equal(await page.locator(".log-event--title").count(), 1);

        const missingEvent = await page.goto(`${BASE_URL}/app/logs/999999`, { waitUntil: "domcontentloaded" });
        assert.equal(missingEvent.status(), 404);

        // Overturned GamerTwo event must no longer appear in Overview's top offenders
        await page.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
        const authors = await page.locator(".overview-author--name").allTextContents();
        assert.equal(authors.includes("GamerTwo"), false, "wrong-decision author must be excluded from top offenders");
        assert.equal(authors.includes("ChatterOne"), true);
    });

    await test("all logged-in panel pages have 0 px horizontal overflow at 320 px (EN & PL)", async () => {
        const panelRoutes = ["/app", "/app?days=30", "/app/servers", "/app/channels", "/app/limits", "/app/logs"];

        for (const route of panelRoutes) {
            await assertNoOverflow(page, route, `panel EN ${route}`);
        }

        // Open Limits message-check result table popup at 320 px too
        await page.goto(`${BASE_URL}/app/limits`, { waitUntil: "domcontentloaded" });
        await page.click(".limits-check--trigger");
        await page.waitForSelector("#message-check-dialog[open]");
        await page.fill(".message-check--text", "badword");
        await page.click(".message-check--submit");
        await page.waitForSelector(".message-check--result:not([hidden])");
        await assertNoOverflow(page, null, "panel EN /app/limits (message-check popup open)");
        await page.click(".message-check--close");

        // Switch UI language to Polish and re-check the densest panel pages at 320 px
        await Promise.all([
            page.waitForNavigation({ waitUntil: "domcontentloaded" }),
            page.click('.available-language[value="pl"]'),
        ]);

        for (const route of ["/app", "/app/channels", "/app/limits", "/app/logs", "/status"]) {
            await assertNoOverflow(page, route, `panel PL ${route}`);
        }
    });

    await test("logout ends the session and protects /app again", async () => {
        await page.setViewportSize(DESKTOP);
        await page.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
        await Promise.all([
            page.waitForURL("**/"),
            page.click(".sidebar-account--logout"),
        ]);

        await page.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
        assert.equal(new URL(page.url()).pathname, "/login");
    });

    await test("Discord missing-permissions warnings and unreachable API fail closed cleanly", async () => {
        const ctx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const p = await ctx.newPage();

        try {
            await setFakeState({ discordMode: "missing_perms" });

            await p.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.click('a[href="/auth/discord"]'),
            ]);
            await Promise.all([
                p.waitForURL("**/app"),
                p.click(".servers-card--manage"),
            ]);

            assert.ok(
                (await p.locator(".overview-card.is-status").textContent()).includes("Missing permissions"),
                "Overview status should warn about missing Discord permissions",
            );

            await p.goto(`${BASE_URL}/app/channels`, { waitUntil: "domcontentloaded" });
            const warningText = await p.locator(".channels-warning").first().textContent();
            assert.ok(warningText.includes("Manage Messages"), `expected Manage Messages in warning, got: ${warningText}`);
            assert.ok(warningText.includes("Moderate Members"), `expected Moderate Members in warning, got: ${warningText}`);

            // Simulate Discord API outage during a fresh write-time permission check
            await setFakeState({ discordMode: "unreachable" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.locator('form[action="/app/channels/status"] button[type="submit"]').first().click(),
            ]);

            const bannerText = await p.locator(".panel-error").first().textContent();
            assert.ok(
                bannerText.includes("Discord did not answer"),
                `expected Discord unreachable banner, got: ${bannerText}`,
            );
        } finally {
            await setFakeState({ discordMode: "ok" });
            await ctx.close();
        }
    });

    await test("Twitch login, /mod warning banner, connect/disconnect own channel, and 320 px layout", async () => {
        const ctx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const p = await ctx.newPage();

        try {
            await setFakeState({ twitchMode: "ok", twitchAddModStatus: 204 });

            await p.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.click('a[href="/auth/twitch"]'),
            ]);

            assert.equal(await p.locator(".servers-card").count(), 2);

            // Manage FriendStream (seeded with bot_is_moderator = false; user is moderator, not owner)
            const friendCard = p.locator('.servers-card:has-text("FriendStream")');
            await Promise.all([
                p.waitForURL("**/app"),
                friendCard.locator(".servers-card--manage").click(),
            ]);

            const overviewStatus = await p.locator(".overview-card.is-status").textContent();
            assert.ok(overviewStatus.includes("Not a moderator"), `expected Not a moderator on Overview, got: ${overviewStatus}`);
            assert.ok(overviewStatus.includes("/mod ChatWardenBot"), `expected /mod hint on Overview, got: ${overviewStatus}`);

            await p.goto(`${BASE_URL}/app/channels`, { waitUntil: "domcontentloaded" });
            const modBanner = await p.locator(".panel-error").first().textContent();
            assert.ok(modBanner.includes("/mod ChatWardenBot"), `expected /mod banner on Channels, got: ${modBanner}`);
            assert.equal(await p.locator('a[href^="/app/channels?disconnect="]').count(), 0, "non-owner moderator must not see Disconnect");
            assert.equal(await p.locator(".exemptions").count(), 0, "Twitch should not show Discord role exemptions");

            // Connect user's own Twitch channel (TestStreamer) through /auth/twitch/connect -> addModerator -> /app/channels
            await p.goto(`${BASE_URL}/app/servers`, { waitUntil: "domcontentloaded" });
            await Promise.all([
                p.waitForURL("**/app/channels"),
                p.click('a[href="/app/servers/connect"]'),
            ]);

            const notice = await p.locator(".panel-notice").first().textContent();
            assert.ok(notice.includes("now its moderator"), `expected moderator added notice, got: ${notice}`);
            assert.ok((await p.locator(".panel-card--status").first().textContent()).includes("Moderated"));
            assert.equal(await p.locator('a[href="/app/channels?disconnect=1"]').count(), 1, "channel owner should see Disconnect");

            // Verify 0 px horizontal overflow at 320 px on all Twitch panel pages
            for (const route of ["/app", "/app/servers", "/app/channels", "/app/limits", "/app/logs"]) {
                await assertNoOverflow(p, route, `Twitch panel ${route}`);
            }

            // Disconnect own channel and verify Connect returns on /app/servers
            await p.setViewportSize(DESKTOP);
            await p.goto(`${BASE_URL}/app/channels?disconnect=1`, { waitUntil: "domcontentloaded" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.click('form[action="/app/channels/disconnect"] button[type="submit"]'),
            ]);
            assert.equal(await p.locator('a[href="/app/servers/connect"]').count(), 1);
        } finally {
            await setFakeState({ twitchMode: "ok", twitchAddModStatus: 204 });
            await ctx.close();
        }
    });

    await test("Twitch revoked token ends session (/login?error=revoked) and outage recovers cleanly", async () => {
        const ctx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const p = await ctx.newPage();

        try {
            await setFakeState({ twitchMode: "ok" });

            await p.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.click('a[href="/auth/twitch"]'),
            ]);
            await Promise.all([
                p.waitForURL("**/app"),
                p.locator('.servers-card:has-text("FriendStream") .servers-card--manage').click(),
            ]);

            // Part 1: transient Twitch outage fails closed with inline banner, returns 503 JSON on check-message, and recovers
            await p.goto(`${BASE_URL}/app/channels`, { waitUntil: "domcontentloaded" });
            const csrf = await p.locator('form[action="/app/channels/status"] input[name="csrf"]').first().inputValue();

            await setFakeState({ twitchMode: "unreachable" });
            await Promise.all([
                p.waitForURL("**/app/servers"),
                p.locator('form[action="/app/channels/status"] button[type="submit"]').first().click(),
            ]);

            const outageBanner = await p.locator(".panel-error").first().textContent();
            assert.ok(outageBanner.includes("Twitch did not answer"), `expected Twitch outage banner, got: ${outageBanner}`);

            const checkOutageStatus = await p.evaluate(async (token) => {
                const res = await fetch("/app/check-message", {
                    method: "POST",
                    headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
                    body: JSON.stringify({ text: "hello", language: "en" }),
                });
                return res.status;
            }, csrf);
            assert.equal(checkOutageStatus, 503);

            // Recovery: once Twitch answers again, /app reopens the managed channel without re-logging in
            await setFakeState({ twitchMode: "ok" });
            await p.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
            assert.equal(new URL(p.url()).pathname, "/app");

            // Part 2: revoked Twitch token (HTTP 401) ends session and sends user to /login?error=revoked
            await p.goto(`${BASE_URL}/app/channels`, { waitUntil: "domcontentloaded" });
            await setFakeState({ twitchMode: "revoked" });
            await Promise.all([
                p.waitForURL("**/login?error=revoked"),
                p.locator('form[action="/app/channels/status"] button[type="submit"]').first().click(),
            ]);

            assert.ok((await p.locator(".login-error").textContent()).includes("revoked"));
            await p.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
            assert.equal(new URL(p.url()).pathname, "/login");
        } finally {
            await setFakeState({ twitchMode: "ok" });
            await ctx.close();
        }
    });

    await test("Overview weekly email summary popup saves settings, delivers MIME email over SMTP, rate-limits, and fits 320 px", async () => {
        const ctx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const p = await ctx.newPage();

        try {
            await setFakeState({ discordMode: "ok", clearEmails: true });

            await p.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([p.waitForURL("**/app/servers"), p.click('a[href="/auth/discord"]')]);
            await Promise.all([p.waitForURL("**/app"), p.click(".servers-card--manage")]);

            // Open the top-right Weekly report popup and save email + Polish language
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            await p.fill("#report-email", "mod@example.com");
            await p.selectOption("#report-language", "pl");
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('form[action="/app/report/settings"] button[type="submit"]'),
            ]);

            // New address requires single-use email confirmation before weekly summaries activate
            assert.ok((await p.locator(".panel-notice").first().textContent()).includes("Confirmation link sent"));
            assert.equal(await p.locator(".overview-report--trigger.is-active").count(), 0);
            assert.equal(await p.locator(".overview-report--dot.is-pending").count(), 1);

            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            assert.equal(await p.locator("#report-email").inputValue(), "mod@example.com");
            assert.equal(await p.locator(".overview-report--pending").count(), 1);
            assert.equal(await p.locator('form[action="/app/report/send"]').count(), 0);
            await assertNoOverflow(p, null, "Overview pending report popup EN @320px");
            await p.click(".overview-report--close");

            // Direct POST to /app/report/send while unverified must be refused server-side
            const csrfBeforeVerify = await p.locator('form[action="/app/report/settings"] input[name="csrf"]').inputValue();
            const unverifiedSend = await p.request.post(`${BASE_URL}/app/report/send`, {
                headers: { "Sec-Fetch-Site": "same-origin" },
                form: { csrf: csrfBeforeVerify },
            });
            assert.equal(unverifiedSend.status(), 200);
            assert.ok((await unverifiedSend.text()).includes("Confirm the email address"));

            // Inspect captured verification email and extract the single-use confirmation link
            const verifyMailRes = await fetch(`${FAKE_API_URL}/__emails`);
            const { emails: verifyEmails } = await verifyMailRes.json();
            assert.equal(verifyEmails.length, 1, "expected 1 verification email captured");
            assert.equal(verifyEmails[0].rcptTo, "mod@example.com");
            const verifyPart = verifyEmails[0].raw.match(/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+/=\r\n]+)\r\n--/);
            assert.ok(verifyPart, "expected base64 text/plain part in verification email");
            const verifyBody = Buffer.from(verifyPart[1].replace(/\r\n/g, ""), "base64").toString("utf8");
            const tokenMatch = verifyBody.match(/\/report\/verify\?token=([0-9a-f]{64})/);
            assert.ok(tokenMatch, `expected verification link in email body: ${verifyBody}`);
            assert.ok(!verifyBody.includes("Test Guild"), "verification email must not reflect untrusted server names");

            // Open confirmation link -> activates recipient (200), fits 320 px, then reuse fails (400)
            const verifyPath = `/report/verify?token=${tokenMatch[1]}`;
            const verifyOkRes = await p.goto(`${BASE_URL}${verifyPath}`, { waitUntil: "domcontentloaded" });
            assert.equal(verifyOkRes.status(), 200);
            assert.ok((await p.locator(".login-title").textContent()).includes("confirmed"));
            assert.ok((await p.locator(".login-description").textContent()).includes("mod@example.com"));
            await assertNoOverflow(p, null, "Report verification confirmation EN @320px");

            const verifyReuseRes = await p.goto(`${BASE_URL}${verifyPath}`, { waitUntil: "domcontentloaded" });
            assert.equal(verifyReuseRes.status(), 400);
            assert.ok((await p.locator(".login-error").textContent()).includes("already been used"));

            // Back on Overview: verified dot is active and test summary button is available
            await setFakeState({ clearEmails: true });
            await p.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
            assert.equal(await p.locator(".overview-report--trigger.is-active").count(), 1);

            // Verify 0 px horizontal overflow at 320 px on Overview (closed + open popup, EN & PL)
            await assertNoOverflow(p, null, "Overview with report button EN @320px");
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            assert.equal(await p.locator("#report-email").inputValue(), "mod@example.com");
            assert.equal(await p.locator('form[action="/app/report/send"] button[type="submit"]').count(), 1);
            await assertNoOverflow(p, null, "Overview report popup open EN @320px");
            await p.click(".overview-report--close");

            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('.available-language[value="pl"]'),
            ]);
            await assertNoOverflow(p, null, "Overview with report button PL @320px");
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            await assertNoOverflow(p, null, "Overview report popup open PL @320px");
            await p.click(".overview-report--close");

            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('.available-language[value="en"]'),
            ]);
            await p.setViewportSize(DESKTOP);

            // Open popup and trigger immediate test summary email -> inspect SMTP payload
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('form[action="/app/report/send"] button[type="submit"]'),
            ]);
            assert.ok((await p.locator(".panel-notice").first().textContent()).includes("sent"));

            const mailRes = await fetch(`${FAKE_API_URL}/__emails`);
            const { emails } = await mailRes.json();
            assert.equal(emails.length, 1, "expected 1 SMTP email captured");
            assert.equal(emails[0].mailFrom, "noreply@chatwarden.example");
            assert.equal(emails[0].rcptTo, "mod@example.com");
            assert.ok(emails[0].raw.includes("Content-Type: multipart/alternative"));
            assert.ok(emails[0].raw.includes("Subject: =?UTF-8?B?"));

            // Decode the base64 text/plain body and verify real Polish server stats are inside
            const textMatch = emails[0].raw.match(/Content-Type: text\/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n([A-Za-z0-9+/=\r\n]+)\r\n--/);
            assert.ok(textMatch, "expected base64 text/plain MIME part");
            const decodedText = Buffer.from(textMatch[1].replace(/\r\n/g, ""), "base64").toString("utf8");
            assert.ok(decodedText.includes("Test Guild"), `expected Test Guild in body: ${decodedText}`);
            assert.ok(decodedText.includes("Sprawdzone wiadomości: 3"), `expected 3 checked messages in body: ${decodedText}`);

            // Immediate second send from a brand-new session is still blocked by the DB-backed per-server cooldown
            const ctx2 = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
            const p2 = await ctx2.newPage();
            try {
                await p2.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
                await Promise.all([p2.waitForURL("**/app/servers"), p2.click('a[href="/auth/discord"]')]);
                await Promise.all([p2.waitForURL("**/app"), p2.click(".servers-card--manage")]);
                await p2.click(".overview-report--trigger");
                await p2.waitForSelector("#weekly-report-dialog[open]");
                await Promise.all([
                    p2.waitForNavigation({ waitUntil: "domcontentloaded" }),
                    p2.click('form[action="/app/report/send"] button[type="submit"]'),
                ]);
                assert.ok((await p2.locator(".panel-notice.is-error").first().textContent()).includes("Wait a few minutes"));
            } finally {
                await ctx2.close();
            }

            // Clear email in popup to disable weekly summaries
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            await p.fill("#report-email", "");
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('form[action="/app/report/settings"] button[type="submit"]'),
            ]);
            assert.ok((await p.locator(".panel-notice").first().textContent()).includes("turned off"));
            assert.equal(await p.locator(".overview-report--trigger.is-active").count(), 0);

            // Clearing the email must NOT reset report_verify_sent_at cooldown (prevents spam-relay bypass)
            await p.click(".overview-report--trigger");
            await p.waitForSelector("#weekly-report-dialog[open]");
            await p.fill("#report-email", "another@example.com");
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click('form[action="/app/report/settings"] button[type="submit"]'),
            ]);
            assert.ok((await p.locator(".panel-notice.is-error").first().textContent()).includes("confirmation link was just sent"));
        } finally {
            await setFakeState({ discordMode: "ok", clearEmails: true });
            await ctx.close();
        }
    });

    await test("Report a bug modal opens on the same page, validates screenshot upload, returns to the page, and fits 320 px", async () => {
        const ctx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const p = await ctx.newPage();

        try {
            await p.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([p.waitForURL("**/app/servers"), p.click('a[href="/auth/discord"]')]);
            await Promise.all([p.waitForURL("**/app"), p.click(".servers-card--manage")]);
            await p.goto(`${BASE_URL}/app/logs`, { waitUntil: "domcontentloaded" });

            // Open modal directly from the sidebar button without leaving /app/logs
            await p.click("[data-bug-open]");
            await p.waitForSelector("#bug-report-dialog[open]");
            assert.equal(new URL(p.url()).pathname, "/app/logs");

            // 1. Disguised PHP script with .png extension is rejected server-side by finfo/getimagesize
            await p.fill("#bug-title", "Disguised upload test");
            await p.fill("#bug-description", "Trying to upload a PHP payload renamed to PNG.");
            await p.setInputFiles("#bug-screenshot", {
                name: "evil.png",
                mimeType: "image/png",
                buffer: Buffer.from("<?php echo 'hacked'; ?>", "utf8"),
            });
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click("[data-bug-submit]"),
            ]);
            assert.equal(new URL(p.url()).pathname, "/app/logs");
            assert.ok(
                (await p.locator(".panel-notice.is-error").first().textContent()).includes("Only real PNG"),
                "expected disguised PHP file to be rejected server-side",
            );

            // 2. Valid PNG screenshot uploads cleanly and returns to the same page
            const tinyPng = Buffer.from(
                "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADUlEQVQI12Pon/P/PwAHEgMqrOJI9AAAAABJRU5ErkJggg==",
                "base64",
            );
            await p.click("[data-bug-open]");
            await p.waitForSelector("#bug-report-dialog[open]");
            await p.fill("#bug-title", "Bot missed edited spam");
            await p.fill("#bug-description", "Steps to reproduce: edit a message on #general into a phishing link.");
            await p.setInputFiles("#bug-screenshot", {
                name: "evidence.png",
                mimeType: "image/png",
                buffer: tinyPng,
            });
            assert.ok((await p.locator("[data-file-name]").textContent()).includes("evidence.png"));

            // 0 px horizontal overflow at 320 px with open modal + selected file chip
            await assertNoOverflow(p, null, "panel EN /app/logs (bug modal open)");
            const dialogOverflow = await p.evaluate(() => {
                const d = document.getElementById("bug-report-dialog");
                return d ? d.scrollWidth - d.clientWidth : 0;
            });
            assert.ok(dialogOverflow <= 1, `bug modal horizontal overflow at 320px: ${dialogOverflow}px`);
            await p.setViewportSize(DESKTOP);

            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click("[data-bug-submit]"),
            ]);
            assert.equal(new URL(p.url()).pathname, "/app/logs");
            assert.ok((await p.locator(".panel-notice").first().textContent()).includes("submitted"));

            // 3. Direct visit to /app/bugs redirects to /app and auto-opens the modal
            await p.goto(`${BASE_URL}/app/bugs`, { waitUntil: "domcontentloaded" });
            assert.equal(new URL(p.url()).pathname, "/app");
            await p.waitForSelector("#bug-report-dialog[open]");

            // 4. Per-server daily limit (5 reports / 24h) blocks the 6th submission
            await p.goto(`${BASE_URL}/app`, { waitUntil: "domcontentloaded" });
            for (let i = 2; i <= 5; i++) {
                await p.click("[data-bug-open]");
                await p.waitForSelector("#bug-report-dialog[open]");
                await p.fill("#bug-title", `Rate limit probe #${i}`);
                await p.fill("#bug-description", `Automated daily quota probe number ${i} for this server.`);
                await Promise.all([
                    p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                    p.click("[data-bug-submit]"),
                ]);
                assert.ok((await p.locator(".panel-notice").first().textContent()).includes("submitted"));
            }

            await p.click("[data-bug-open]");
            await p.waitForSelector("#bug-report-dialog[open]");
            await p.fill("#bug-title", "Rate limit probe #6");
            await p.fill("#bug-description", "Sixth report within 24 hours should be refused by the DB quota.");
            await Promise.all([
                p.waitForNavigation({ waitUntil: "domcontentloaded" }),
                p.click("[data-bug-submit]"),
            ]);
            assert.ok(
                (await p.locator(".panel-notice.is-error").first().textContent()).includes("Daily bug report limit reached"),
                "expected 6th bug report in 24h to be rate limited",
            );
        } finally {
            await ctx.close();
        }
    });

    await test("Standalone /admin enforces 403 for regular users, authenticates via admin_users, reviews bugs and flagged logs, fits 320 px, and logs out", async () => {
        const userCtx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const adminCtx = await browser.newContext({ viewport: DESKTOP, locale: "en-US" });
        const userPage = await userCtx.newPage();
        const adminPage = await adminCtx.newPage();

        try {
            // 1. Unauthenticated guest visiting /admin is redirected to /admin/login,
            //    and scheme-relative "//x/admin/login" cannot bypass Nginx exact-match rate limits
            const guestAdminRes = await fetch(`${BASE_URL}/admin`, { redirect: "manual" });
            assert.equal(guestAdminRes.status, 303);
            assert.equal(guestAdminRes.headers.get("location"), "/admin/login");

            const doubleSlashRes = await fetch(`${BASE_URL}//x/admin/login`, { redirect: "manual" });
            assert.equal(doubleSlashRes.status, 400);

            // 2. Logged-in Discord/Twitch USER gets strict 403 Forbidden on all /admin* routes
            await userPage.goto(`${BASE_URL}/login`, { waitUntil: "domcontentloaded" });
            await Promise.all([userPage.waitForURL("**/app/servers"), userPage.click('a[href="/auth/discord"]')]);
            const userAdminRes = await userPage.goto(`${BASE_URL}/admin`, { waitUntil: "domcontentloaded" });
            assert.equal(userAdminRes.status(), 403);
            const userShotRes = await userPage.request.get(`${BASE_URL}/admin/bugs/1/screenshot`);
            assert.equal(userShotRes.status(), 403);
            const userDelRes = await userPage.request.post(`${BASE_URL}/admin/bugs/delete`, {
                headers: { "Sec-Fetch-Site": "same-origin" },
                form: { id: "1", csrf: "invalid" },
            });
            assert.equal(userDelRes.status(), 403);

            // 3. Standalone /admin/login rejects wrong password with a generic error and fits 320 px
            await assertNoOverflow(adminPage, "/admin/login", "admin EN /admin/login");
            await adminPage.setViewportSize(DESKTOP);
            await adminPage.fill("#admin-username", "admin");
            await adminPage.fill("#admin-password", "WrongPassword!");
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                adminPage.click(".admin-submit"),
            ]);
            assert.equal(new URL(adminPage.url()).pathname, "/admin/login");
            assert.ok((await adminPage.locator(".login-error").textContent()).includes("Invalid username or password"));

            // 4. Valid standalone DB credentials (case-insensitive username) log in to /admin
            await adminPage.fill("#admin-username", "Admin");
            await adminPage.fill("#admin-password", "TestAdmin123!");
            await Promise.all([
                adminPage.waitForURL("**/admin"),
                adminPage.click(".admin-submit"),
            ]);
            assert.ok((await adminPage.locator(".admin-account--name").textContent()).includes("admin"));

            // Bug reports tab shows the report submitted in Test 16 via bug_report_overview SQL view
            const card = adminPage.locator('.admin-card:has-text("Bot missed edited spam")');
            assert.equal(await card.count(), 1);
            const shotSrc = await card.locator(".admin-shot--img").getAttribute("src");
            assert.ok(/^\/admin\/bugs\/\d+\/screenshot$/.test(shotSrc || ""), `unexpected screenshot URL: ${shotSrc}`);

            const shotRes = await adminPage.request.get(`${BASE_URL}${shotSrc}`);
            assert.equal(shotRes.status(), 200);
            assert.equal(shotRes.headers()["content-type"], "image/png");
            assert.equal(shotRes.headers()["x-content-type-options"], "nosniff");
            assert.equal(shotRes.headers()["cache-control"], "no-store");

            const anonShotRes = await fetch(`${BASE_URL}${shotSrc}`, { redirect: "manual" });
            assert.equal(anonShotRes.status, 303);
            assert.equal(anonShotRes.headers.get("location"), "/admin/login");

            // 0 px horizontal overflow at 320 px on both /admin tabs (EN & PL)
            await assertNoOverflow(adminPage, null, "admin EN /admin?tab=bugs");
            await assertNoOverflow(adminPage, "/admin?tab=flagged", "admin EN /admin?tab=flagged");
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                adminPage.click('.available-language[value="pl"]'),
            ]);
            await assertNoOverflow(adminPage, null, "admin PL /admin?tab=flagged");
            await assertNoOverflow(adminPage, "/admin?tab=bugs", "admin PL /admin?tab=bugs");
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                adminPage.click('.available-language[value="en"]'),
            ]);
            await adminPage.setViewportSize(DESKTOP);

            // Flagged decisions tab shows the wrong decision marked in Test 9 via wrong_decision_events SQL view
            await adminPage.goto(`${BASE_URL}/admin?tab=flagged`, { waitUntil: "domcontentloaded" });
            assert.ok((await adminPage.locator(".admin-flagged--item").first().textContent()).includes("this boss killed me again"));
            await adminPage.goto(`${BASE_URL}/admin?tab=flagged&category=harassment`, { waitUntil: "domcontentloaded" });
            assert.equal(await adminPage.locator(".admin-flagged--item").count(), 1);

            // Resolve and two-step delete the bug report -> DB row + stored screenshot removed (404)
            await adminPage.goto(`${BASE_URL}/admin?tab=bugs`, { waitUntil: "domcontentloaded" });
            const bugCard = adminPage.locator('.admin-card:has-text("Bot missed edited spam")');
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                bugCard.locator(".admin-btn.is-status").click(),
            ]);
            assert.ok((await adminPage.locator(".admin-notice").textContent()).includes("resolved"));

            await adminPage.goto(`${BASE_URL}/admin?tab=bugs&status=resolved`, { waitUntil: "domcontentloaded" });
            const resolvedCard = adminPage.locator('.admin-card:has-text("Bot missed edited spam")');
            assert.equal(await resolvedCard.count(), 1);

            // First click opens inline confirmation without deleting
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                resolvedCard.locator(".admin-btn.is-delete").click(),
            ]);
            const confirmingCard = adminPage.locator('.admin-card.is-confirming:has-text("Bot missed edited spam")');
            assert.equal(await confirmingCard.count(), 1);

            // Confirm delete removes DB row and stored screenshot file (404)
            await Promise.all([
                adminPage.waitForNavigation({ waitUntil: "domcontentloaded" }),
                confirmingCard.locator(".admin-btn.is-delete-confirm").click(),
            ]);
            assert.ok((await adminPage.locator(".admin-notice").textContent()).includes("deleted"));
            assert.equal(await adminPage.locator('.admin-card:has-text("Bot missed edited spam")').count(), 0);

            const goneRes = await adminPage.request.get(`${BASE_URL}${shotSrc}`);
            assert.equal(goneRes.status(), 404);

            // 5. Logout destroys the admin session and blocks /admin again
            await Promise.all([
                adminPage.waitForURL("**/admin/login"),
                adminPage.click(".admin-logout"),
            ]);
            await adminPage.goto(`${BASE_URL}/admin`, { waitUntil: "domcontentloaded" });
            assert.equal(new URL(adminPage.url()).pathname, "/admin/login");
        } finally {
            await userCtx.close();
            await adminCtx.close();
        }
    });
} finally {
    await setFakeState({ discordMode: "ok", twitchMode: "ok", twitchAddModStatus: 204 }).catch(() => {});
    await browser.close();
}

console.log(`\nE2E summary: ${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
