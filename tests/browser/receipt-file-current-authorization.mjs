import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8094";
const fixtureDatabase = "/tmp/kardorost-phase139final-receipt-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase139final-browser-config.json";

assert(
    base &&
        password &&
        process.env.BROWSER_STUDENT_PHONE &&
        process.env.BROWSER_COACH_PHONE &&
        process.env.BROWSER_ADMIN_PHONE,
    "Supply isolated browser fixture credentials and BROWSER_BASE_URL.",
);
assert(
    ["127.0.0.1", "localhost"].includes(new URL(base).hostname),
    "This workflow only mutates a local fixture.",
);
assert(
    new URL(base).port === fixturePort &&
        process.env.DB_DATABASE === fixtureDatabase &&
        process.env.BROWSER_PHP_BINARY,
    "Owned phase139final receipt fixture only",
);
const target = await (
    await fetch(
        "http://127.0.0.1:9222/json/new?" + encodeURIComponent(base + "/login"),
        { method: "PUT" },
    )
).json();
const socket = new WebSocket(target.webSocketDebuggerUrl);
await new Promise((resolve) =>
    socket.addEventListener("open", resolve, { once: true }),
);
let id = 0;
const pending = new Map();
const exceptions = [];
const activeRequests = new Set();
let loginRetryAfter = 0;
const externalRequests = [];
socket.addEventListener("message", (event) => {
    const m = JSON.parse(event.data);
    if (
        m.method === "Network.requestWillBeSent" &&
        /^https?:/.test(m.params.request.url) &&
        new URL(m.params.request.url).origin !== new URL(base).origin
    )
        externalRequests.push(m.params.request.url);
    if (
        m.method === "Network.responseReceived" &&
        m.params.response.status === 429 &&
        new URL(m.params.response.url).pathname === "/login"
    ) {
        const entry = Object.entries(m.params.response.headers).find(
            ([name]) => name.toLowerCase() === "retry-after",
        );
        const seconds = Number(entry?.[1]);
        if (Number.isInteger(seconds) && seconds > 0 && seconds <= 60)
            loginRetryAfter = seconds;
    }

    if (
        m.method === "Network.requestWillBeSent" &&
        ["XHR", "Fetch"].includes(m.params.type)
    )
        activeRequests.add(m.params.requestId);
    if (["Network.loadingFinished", "Network.loadingFailed"].includes(m.method))
        activeRequests.delete(m.params.requestId);
    if (m.method === "Runtime.consoleAPICalled" && m.params.type === "error")
        exceptions.push(
            "console: " +
                m.params.args
                    .map((a) => a.description || a.value || "")
                    .join(" "),
        );
    if (m.method === "Runtime.exceptionThrown")
        exceptions.push(m.params.exceptionDetails.text);
    if (m.id) {
        const p = pending.get(m.id);
        if (m.error) p.reject(m.error);
        else p.resolve(m.result);
        pending.delete(m.id);
    }
});
function send(method, params = {}) {
    return new Promise((resolve, reject) => {
        const n = ++id;
        pending.set(n, { resolve, reject });
        socket.send(JSON.stringify({ id: n, method, params }));
    });
}
await send("Runtime.enable");
await send("Page.enable");
await send("Network.enable");
async function evaluate(expression) {
    const r = await send("Runtime.evaluate", {
        expression,
        returnByValue: true,
        awaitPromise: true,
    });
    if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails));
    return r.result.value;
}
async function until(expression) {
    for (let i = 0; i < 100; i++) {
        if (await evaluate(expression)) return;
        await new Promise((r) => setTimeout(r, 100));
    }
    throw new Error(
        "Timed out: " +
            expression +
            "\n" +
            (await evaluate("document.body.innerText")),
    );
}
async function goto(path) {
    await networkIdle();
    await evaluate("document.documentElement.dataset.qaNavigation='previous'");
    if (await evaluate(`location.href===${JSON.stringify(base + path)}`)) {
        await send("Page.reload", { ignoreCache: true });
    } else {
        await send("Page.navigate", { url: base + path });
    }
    await until(
        `location.pathname===${JSON.stringify(path.split("?")[0])} && !!document.querySelector('main') && document.documentElement.dataset.qaNavigation!=='previous' && document.readyState==='complete'`,
    );
    await networkIdle();
}

async function fill(selector, value) {
    await evaluate(
        `(()=>{const el=document.querySelector(${JSON.stringify(selector)});if(!el)throw Error('Missing input');el.value=${JSON.stringify(value)};el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new Event('change',{bubbles:true}));})()`,
    );
}
async function submit(selector) {
    lease();
    await evaluate(
        `document.querySelector(${JSON.stringify(selector)}).requestSubmit()`,
    );
}
async function networkIdle() {
    let stable = 0;
    for (let index = 0; index < 100; index++) {
        stable = activeRequests.size === 0 ? stable + 1 : 0;
        if (stable >= 3) return;
        await new Promise((resolve) => setTimeout(resolve, 100));
    }
    throw new Error(
        "Previous navigation did not finish before switching fixture accounts",
    );
}
async function login(
    role,
    phone = process.env["BROWSER_" + role.toUpperCase() + "_PHONE"],
) {
    for (let attempt = 0; attempt < 3; attempt++) {
        await networkIdle();
        await send("Page.navigate", { url: "about:blank" });
        await until("location.href==='about:blank'");
        await send("Network.clearBrowserCookies");
        await send("Page.navigate", { url: base + "/login" });
        await until("!!document.querySelector('input[name=password]')");
        await networkIdle();
        await fill("[name=phone]", phone);
        await fill("[name=password]", password);
        loginRetryAfter = 0;
        await submit("form");
        for (let index = 0; index < 100; index++) {
            if (
                await evaluate(
                    `location.pathname==='/${role === "org_admin" ? "organization" : role}'`,
                )
            )
                return;
            if (loginRetryAfter > 0) break;
            await new Promise((resolve) => setTimeout(resolve, 100));
        }
        assert(
            loginRetryAfter > 0,
            "Fixture login must either finish or return an actual bounded Retry-After.",
        );
        await networkIdle();
        console.log(
            "Honoring actual login Retry-After: " +
                loginRetryAfter +
                " seconds.",
        );
        const deadline = Date.now() + loginRetryAfter * 1000 + 250;
        while (Date.now() < deadline)
            await new Promise((resolve) =>
                setTimeout(resolve, Math.min(20000, deadline - Date.now())),
            );
    }
    throw new Error(
        "Fixture login remained rate limited after three bounded attempts.",
    );
}

function lease() {
    assert(
        process.env.KARDOROST_LEASE_OWNER,
        "Supply the active delivery lease owner.",
    );
    execFileSync(
        "python3",
        [
            "/workspace/work/kardorost-autonomy-lease.py",
            "touch",
            process.env.KARDOROST_LEASE_OWNER,
        ],
        { stdio: "pipe" },
    );
}

async function props() {
    return evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
}
async function status(path) {
    return evaluate(
        `fetch(${JSON.stringify(path)},{headers:{Accept:'text/html'}}).then(async r=>{await r.text();return r.status;})`,
    );
}
async function responsive(focus, name) {
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        await new Promise((resolve) => setTimeout(resolve, 500));
        const geometry = await evaluate(
            "({width:innerWidth,scroll:document.documentElement.scrollWidth,wide:Array.from(document.querySelectorAll('main *')).map(el=>({tag:el.tagName,css:el.className,left:el.getBoundingClientRect().left,right:el.getBoundingClientRect().right,width:el.getBoundingClientRect().width})).filter(x=>x.left < -1 || x.right > 321).slice(0,20)})",
        );
        if (geometry.width !== width) {
            console.log(
                JSON.stringify(
                    await evaluate(
                        "({root:Array.from(document.querySelectorAll('body,#app,main,.sidebar,.topbar,.app-layout,.main-content')).map(el=>({tag:el.tagName,css:el.className,rect:JSON.stringify(el.getBoundingClientRect()),scroll:el.scrollWidth,client:el.clientWidth,transform:getComputedStyle(el).transform})),screen:screen.width,viewport:visualViewport.width})",
                    ),
                ),
            );
            lease();
            const diagnostic = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase139final-geometry-${crypto.randomUUID()}.png`,
                Buffer.from(diagnostic.data, "base64"),
                { flag: "wx" },
            );
        }
        assert.equal(geometry.width, width, JSON.stringify(geometry));
        await evaluate(
            "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
        );
        assert(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+1",
            ),
            "No overflow " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('.financial-enrollment h2, .payment-history-row h3, .receipt-review-card h3, .receipt-review-card .caption')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
            ),
            "All action and assignment titles readable " + width,
        );
        if (width === 390) {
            await evaluate(
                `document.querySelector(${JSON.stringify(focus)})?.scrollIntoView({block:'center'})`,
            );
            await evaluate(
                "Promise.all(document.getAnimations().map(a=>a.finished.catch(()=>{})))",
            );
            lease();
            const shot = await send("Page.captureScreenshot", {
                format: "png",
            });
            await writeFile(
                `/tmp/kardorost-phase139final-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert(password === fixture.password, "Own fixture credentials required");
function verify() {
    return JSON.parse(
        execFileSync(
            process.env.BROWSER_PHP_BINARY,
            ["/tmp/kardorost-phase139final-browser-verify.php"],
            { cwd: process.cwd(), env: process.env, encoding: "utf8" },
        ),
    );
}
async function download(path, sha, expected = 200) {
    const result = await evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(path)});const bytes=await r.arrayBuffer();return {status:r.status,sha:Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',bytes))).map(x=>x.toString(16).padStart(2,'0')).join(''),headers:Object.fromEntries(r.headers)};})()`,
    );
    assert.equal(result.status, expected, path);
    if (expected === 200) {
        assert.equal(result.sha, sha);
        assert(result.headers["cache-control"].includes("private"));
        assert(result.headers["cache-control"].includes("no-store"));
        assert(result.headers["content-disposition"].includes("attachment"));
        assert.equal(result.headers["content-type"], "application/pdf");
        assert.equal(result.headers["x-content-type-options"], "nosniff");
        assert.equal(result.headers["referrer-policy"], "no-referrer");
        assert.equal(
            result.headers["x-robots-tag"],
            "noindex, nofollow, noarchive",
        );
    }
}
async function selectOrganization(id) {
    lease();
    const result = await evaluate(
        `(async()=>{const token=decodeURIComponent(document.cookie.split('; ').find(x=>x.startsWith('XSRF-TOKEN=')).slice(11));const r=await fetch('/organization/switch',{method:'POST',headers:{'Content-Type':'application/json','X-XSRF-TOKEN':token,Accept:'application/json'},body:JSON.stringify({organization_id:${id}})});await r.text();return r.status;})()`,
    );
    assert.equal(result, 200);
    await networkIdle();
}
const personal = "/receipts/" + fixture.personal + "/file";
const organization = "/receipts/" + fixture.organization + "/file";
let initial;
try {
    initial = verify();
    assert.equal(initial.pending_receipts, 2);
    assert.equal(initial.pending_review_payments, 2);
    assert.equal(initial.allocations, 0);
    assert.equal(initial.captured_payments, 0);
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("student");
    await goto("/finance");
    assert.equal(await evaluate("document.documentElement.dir"), "rtl");
    const href = await evaluate(
        `document.querySelector('a[href$=${JSON.stringify(personal)}]')?.getAttribute('href')`,
    );
    assert(
        href && new URL(href, base).pathname === personal,
        "Actual finance receipt link required",
    );
    await download(href, fixture.personal_sha);
    await download(organization, null, 403);
    assert.equal(await status(fixture.personal_public_path), 403);
    assert.equal(await evaluate("!!window.receiptInjected"), false);
    await responsive('a[href$="' + personal + '"]', "receipt-student");
    await login("admin");
    await goto("/admin/finance?tab=receipts");
    const adminLinks = await evaluate(
        "Array.from(document.querySelectorAll('a')).map(a=>a.getAttribute('href'))",
    );
    assert(adminLinks.some((h) => h && new URL(h, base).pathname === personal));
    await download(personal, fixture.personal_sha);
    await download(organization, fixture.organization_sha);
    await responsive("main", "receipt-admin");
    await login("org_admin");
    await selectOrganization(fixture.organization_id);
    await goto("/organization/invoices/" + fixture.invoice);
    const managerLinks = await evaluate(
        "Array.from(document.querySelectorAll('a')).map(a=>a.getAttribute('href'))",
    );
    assert(
        managerLinks.some(
            (h) => h && new URL(h, base).pathname === organization,
        ),
    );
    await download(organization, fixture.organization_sha);
    await download(personal, null, 403);
    assert.equal(await status(fixture.organization_public_path), 403);
    await responsive("main", "receipt-organization");
    await selectOrganization(fixture.other_organization_id);
    await download(organization, null, 403);
    await selectOrganization(fixture.organization_id);
    await download(organization, fixture.organization_sha);
    await login("coach");
    await download(personal, null, 403);
    await download(organization, null, 403);
    await login("student", "989121234694");
    await download(personal, null, 403);
    await download(organization, null, 403);
    await networkIdle();
    const after = verify();
    assert.equal(
        after.invoice_page_view_audits,
        initial.invoice_page_view_audits + 1,
    );
    const { invoice_page_view_audits: oldViews, ...beforeStable } = initial;
    const { invoice_page_view_audits: newViews, ...afterStable } = after;
    assert.deepEqual(afterStable, beforeStable);
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            actual_receipt_services: 2,
            exact_authorized_file_hashes_and_private_headers: true,
            owner_admin_current_selected_manager: true,
            foreign_coach_student_and_wrong_selected_organization_forbidden: true,
            public_private_paths: 403,
            widths: [320, 390, 768, 1440],
            timezone: "America/New_York",
            script_execution: false,
            external_requests: 0,
            only_one_invoice_page_view_audit_added: true,
            ...after,
        }),
    );
} finally {
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
    socket.close();
}
