import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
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
    new URL(base).port === "8068" &&
        process.env.DB_DATABASE ===
            "/tmp/kardorost-phase120-operational-report-browser.sqlite" &&
        process.env.BROWSER_PHP_BINARY,
    "Owned seven-user phase120 operational report fixture only",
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
    await send("Page.navigate", { url: base + path });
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
            if (await evaluate(`location.pathname==='/${role}'`)) return;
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

async function click(selector) {
    lease();
    await evaluate(
        `document.querySelector(${JSON.stringify(selector)}).click()`,
    );
    await networkIdle();
}
async function status(path) {
    return evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(path)});await r.arrayBuffer();return r.status})()`,
    );
}
async function responsive() {
    for (const width of [320, 390, 768, 1440]) {
        await send("Emulation.setDeviceMetricsOverride", {
            width,
            height: 900,
            deviceScaleFactor: 1,
            mobile: width < 768,
        });
        await until(`innerWidth===${width}`);
        await evaluate(
            "new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))",
        );
        assert(
            await evaluate(
                "document.documentElement.scrollWidth<=innerWidth+1",
            ),
            "No overflow " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-coach-course-row]')).every(row=>{const title=row.querySelector('.grow');return title&&title.getBoundingClientRect().width>=row.getBoundingClientRect().width*.6})",
            ),
            "Readable coach course titles at " + width,
        );
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-learning-row]')).every(row=>{const summary=row.querySelector('.enrollment-summary'),title=summary?.querySelector('.grow'),actions=row.querySelector('.enrollment-actions');return summary&&title&&actions&&title.getBoundingClientRect().width>=summary.getBoundingClientRect().width*.6&&(!actions.children.length||actions.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1)})",
            ),
            "Readable learning title and actions below summary at " + width,
        );
        assert(
            await evaluate(
                "(()=>{const icon=document.querySelector('.art-label svg'),label=document.querySelector('.art-label');if(!icon||!label)return true;const r=icon.getBoundingClientRect(),l=label.getBoundingClientRect();return r.width>=16&&r.width<=18&&r.height>=16&&r.height<=18&&l.height<50})()",
            ),
            "Welcome label icon stays compact at " + width,
        );
        await evaluate("document.fonts.ready");
        if (
            await evaluate(
                "!!document.querySelector('[data-admin-course-row]')",
            )
        ) {
            assert(
                await evaluate(
                    "Array.from(document.querySelectorAll('[data-admin-course-row]')).every(row=>{const summary=row.querySelector('.admin-course-summary'),title=summary?.querySelector('.grow'),tools=row.querySelector('.admin-course-tools');return title&&tools&&title.getBoundingClientRect().width>=summary.getBoundingClientRect().width*.6&&tools.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1&&Array.from(title.childNodes).filter(n=>n.nodeType===3).every(n=>!n.textContent.trim())})",
                ),
                "Readable course title and separate controls at " + width,
            );
        }
        assert(
            await evaluate(
                "(()=>{return Array.from(document.querySelectorAll('.public-heading h1,[data-public-series-card] h2,[data-public-series-item] h3')).every(h=>{const range=document.createRange();range.selectNodeContents(h);return Array.from(range.getClientRects()).every(r=>r.left>=-1&&r.right<=innerWidth+1)})})()",
            ),
            "Heading visible " +
                width +
                ": " +
                JSON.stringify(
                    await evaluate(
                        "(()=>{const h=document.querySelector('.public-heading h1');return h?{rect:h.getBoundingClientRect().toJSON(),font:getComputedStyle(h).fontSize,text:h.textContent,viewport:innerWidth}:null})()",
                    ),
                ),
        );
    }
}
async function screenshot(path, reload = true, focus = "[data-course-create]") {
    await send("Emulation.setDeviceMetricsOverride", {
        width: 390,
        height: 900,
        deviceScaleFactor: 1,
        mobile: true,
    });
    await until("innerWidth===390");
    await send("Emulation.resetPageScaleFactor");
    if (reload) {
        await evaluate(
            "document.documentElement.dataset.qaScreenshot='previous'",
        );
        await send("Page.reload");
        await until(
            "document.readyState==='complete' && !!document.documentElement && !!document.querySelector('main') && document.documentElement.dataset.qaScreenshot!=='previous'",
        );
    }
    await evaluate("document.fonts.ready");
    await evaluate(
        `(()=>{const editor=document.querySelector(${JSON.stringify(focus)});if(editor)editor.scrollIntoView({block:'start'});else window.scrollTo(0,0)})()`,
    );
    await evaluate(
        "new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)))",
    );
    await until(
        "!document.querySelector('.sidebar') || document.querySelector('.sidebar').getBoundingClientRect().left>=innerWidth-1",
    );
    lease();
    await writeFile(
        path,
        Buffer.from(
            (
                await send("Page.captureScreenshot", {
                    format: "png",
                    captureBeyondViewport: false,
                })
            ).data,
            "base64",
        ),
    );
}

const config = JSON.parse(
    readFileSync("/tmp/kardorost-phase120-browser-config.json", "utf8"),
);
const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase120-operational-report-browser.sqlite'||\App\Models\User::count()!==7||\App\Models\Payment::count()!==44||\App\Models\Enrollment::count()!==2||\App\Models\Course::count()!==2)throw new RuntimeException('Only owned operational120 fixture');$cfg=json_decode(file_get_contents('/tmp/kardorost-phase120-browser-config.json'),true);$ind=[];foreach(array_keys($cfg['independent'])as$t){$q=\Illuminate\Support\Facades\DB::table($t);if($t==='role_user')$q->orderBy('user_id')->orderBy('role_id');elseif($t==='organization_user')$q->orderBy('organization_id')->orderBy('user_id');else$q->orderBy('id');if($t==='audit_events')$q->where('subject_type','!=','operational_report');$ind[$t]=hash('sha256',json_encode($q->get()->all(),JSON_THROW_ON_ERROR));}$audits=\App\Models\AuditEvent::where('subject_type','operational_report')->orderBy('id')->get()->map(fn($e)=>$e->getAttributes())->all();echo json_encode(['hashes'=>$ind,'audits'=>$audits],JSON_THROW_ON_ERROR);`;
function state() {
    return JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            encoding: "utf8",
            env: {
                ...process.env,
                DB_CONNECTION: "sqlite",
                SMS_DRIVER: "disabled",
            },
        }),
    );
}
const initial = state();
assert.deepEqual(initial.hashes, config.independent);
let actor = config.users[2];
const expected = [];
const filters = { from: config.from, to: config.to, dataset: "captures" };
const route = "/admin/reports";
function projection(a) {
    return {
        actor_id: a.actor_id,
        action: a.action,
        metadata:
            typeof a.metadata === "string"
                ? JSON.parse(a.metadata)
                : a.metadata,
    };
}
function audit(kind) {
    expected.push({
        actor_id: actor,
        action: "operational_report." + kind,
        metadata: { ...filters },
    });
}
function verify() {
    const now = state();
    assert.deepEqual(
        now.hashes,
        config.independent,
        "All financial, quote, allocation, role, learning and prior audit rows unchanged",
    );
    assert.deepEqual(
        now.audits.slice(0, initial.audits.length),
        initial.audits,
    );
    assert.deepEqual(now.audits.map(projection), [
        ...initial.audits.map(projection),
        ...expected,
    ]);
}
function check(p, ids, total, page = 1, empty = false) {
    assert.deepEqual(p.filters, filters);
    assert.deepEqual(
        p.records.data.map((r) => r.id),
        ids,
    );
    assert.equal(p.records.total, total);
    assert.equal(p.records.per_page, 20);
    assert.equal(p.records.current_page, page);
    assert.deepEqual(
        p.summary.totals,
        empty
            ? {
                  captured_amount: 0,
                  captured_count: 0,
                  refunded_amount: 0,
                  refunded_count: 0,
                  net_cash_flow: 0,
                  new_accounts: 0,
                  new_enrollments: 0,
              }
            : {
                  captured_amount: 43000,
                  captured_count: 43,
                  refunded_amount: 1000,
                  refunded_count: 1,
                  net_cash_flow: 42000,
                  new_accounts: 7,
                  new_enrollments: 2,
              },
    );
    for (const r of p.records.data) {
        assert.deepEqual(
            Object.keys(r).sort(),
            [
                "id",
                "user_id",
                "purpose",
                "source_id",
                "amount",
                "status",
                "reference",
                "occurred_at",
            ].sort(),
        );
        assert(/T.*[+]03:30$/.test(r.occurred_at));
        if (filters.dataset === "captures") {
            assert.equal(r.amount, 1000);
            assert(["review_required", "refunded"].includes(r.status));
            assert.notEqual(r.id, config.pending_payment_id);
        }
        if (filters.dataset === "refunds") {
            assert.equal(r.amount, 1000);
            assert.equal(r.status, "completed");
            assert.equal(r.reference, "SOFTWARE-ONLY-REFUND-120");
        }
        if (filters.dataset === "enrollments") {
            assert.equal(
                r.amount,
                r.id === config.enrollments[0] ? 0 : 1000000,
            );
            assert.equal(
                r.status,
                r.id === config.enrollments[0] ? "active" : "pending_payment",
            );
        }
    }
    assert(!JSON.stringify(p.records.data).includes(config.private_marker));
    assert.equal(p.summary.purposes.length, 4);
}
async function navigate(page = 1) {
    lease();
    await goto(route + "?" + new URLSearchParams({ ...filters, page }));
    audit("viewed");
    return evaluate(
        "JSON.parse(document.querySelector('script[data-page]').textContent).props",
    );
}
async function props() {
    lease();
    const p = await evaluate(
        `(async()=>{const r=await fetch(location.href,{headers:{'X-Inertia':'true','X-Inertia-Version':JSON.parse(document.querySelector('script[data-page]').textContent).version,Accept:'application/json'}});if(!r.ok)throw Error('Financial report '+r.status);return(await r.json()).props})()`,
    );
    audit("viewed");
    return p;
}
function csvRows(text) {
    const rows = [];
    let row = [],
        cell = "",
        quoted = false;
    for (let i = 0; i < text.length; i++) {
        const c = text[i];
        if (c === '"') {
            if (quoted && text[i + 1] === '"') {
                cell += '"';
                i++;
            } else quoted = !quoted;
        } else if (c === "," && !quoted) {
            row.push(cell);
            cell = "";
        } else if (c === "\n" && !quoted) {
            row.push(cell.replace(/\r$/, ""));
            rows.push(row);
            row = [];
            cell = "";
        } else cell += c;
    }
    if (cell || row.length) {
        row.push(cell);
        rows.push(row);
    }
    return rows;
}

async function exportCsv(total) {
    lease();
    const data = await evaluate(
        `(async()=>{const r=await fetch(${JSON.stringify(route + "/export?" + new URLSearchParams(filters))});const b=new Uint8Array(await r.arrayBuffer());return{status:r.status,type:r.headers.get('content-type'),cache:r.headers.get('cache-control'),nosniff:r.headers.get('x-content-type-options'),prefix:Array.from(b.slice(0,3)),text:new TextDecoder().decode(b.slice(3))}})()`,
    );
    assert.equal(data.status, 200);
    assert.equal(data.type, "text/csv; charset=UTF-8");
    assert.equal(data.cache, "no-store, private");
    assert.equal(data.nosniff, "nosniff");
    assert.deepEqual(data.prefix, [239, 187, 191]);
    assert(!data.text.includes(config.private_marker));
    assert(!data.text.includes("IR820540102680020817909002"));
    const rows = csvRows(data.text);
    assert.equal(rows.length, total + 1);
    assert(rows.every((r) => r.length === 8));
    audit("exported");
    return rows;
}
async function applyDataset(dataset) {
    await fill("[name=dataset]", dataset);
    await submit("form.report-filter");
    filters.dataset = dataset;
    audit("viewed");
    await networkIdle();
    return props();
}
try {
    await send("Emulation.setTimezoneOverride", { timezoneId: "UTC" });
    await login("admin");
    let p = await navigate();
    const ids = [...config.capture_ids].reverse();
    check(p, ids.slice(0, 20), 43);
    verify();
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase120-operational-metrics-mobile.png",
        false,
        ".report-metrics",
    );
    await screenshot(
        "/tmp/kardorost-phase120-operational-records-mobile.png",
        false,
        "[data-report-record]",
    );
    await click(".finance-pagination a:last-of-type");
    audit("viewed");
    await until("new URLSearchParams(location.search).get('page')==='2'");
    p = await props();
    check(p, ids.slice(20, 40), 43, 2);
    p = await navigate(3);
    check(p, ids.slice(40), 43, 3);
    verify();
    const captures = await exportCsv(43);
    assert.deepEqual(
        captures.slice(1).map((r) => Number(r[0])),
        config.capture_ids,
    );
    assert.equal(captures[1][6], "'=SOFTWARE-ONLY-CAPTURE-120-0");
    assert(captures.slice(1).every((r) => Number(r[4]) === 1000));
    verify();
    p = await applyDataset("refunds");
    check(p, [config.refund_id], 1);
    const refunds = await exportCsv(1);
    assert.equal(refunds[1][5], "completed");
    assert.equal(Number(refunds[1][4]), 1000);
    verify();
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase120-operational-refund-mobile.png",
        false,
        "[data-report-record]",
    );
    p = await applyDataset("enrollments");
    check(p, [...config.enrollments].reverse(), 2);
    const enrollments = await exportCsv(2);
    assert.deepEqual(
        enrollments.slice(1).map((r) => Number(r[0])),
        config.enrollments,
    );
    verify();
    const parts = await evaluate(
        `(()=>{const f=new Intl.DateTimeFormat('fa-IR-u-ca-persian-nu-latn',{year:'numeric',month:'numeric',day:'numeric',timeZone:'UTC'});return Object.fromEntries(f.formatToParts(new Date(${JSON.stringify(config.empty_from + "T12:00:00Z")})).filter(p=>['year','month','day'].includes(p.type)).map(p=>[p.type,Number(p.value)]))})()`,
    );
    for (const label of ["از تاریخ", "تا تاریخ"])
        for (const [part, fa] of [
            ["year", "سال"],
            ["month", "ماه"],
            ["day", "روز"],
        ])
            await fill(`[aria-label="${fa} ${label}"]`, String(parts[part]));
    await submit("form.report-filter");
    filters.from = config.empty_from;
    filters.to = config.empty_to;
    audit("viewed");
    await networkIdle();
    p = await props();
    check(p, [], 0, 1, true);
    await exportCsv(0);
    verify();
    await responsive();
    await screenshot(
        "/tmp/kardorost-phase120-operational-empty-mobile.png",
        false,
        ".report-metrics",
    );
    lease();
    assert.equal(
        await evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(route + "?from=2026-02-30&to=2026-03-03")},{headers:{Accept:'application/json'}});await r.text();return r.status})()`,
        ),
        422,
    );
    verify();
    await login("admin", "09121234566");
    actor = config.users[6];
    filters.from = config.from;
    filters.to = config.to;
    filters.dataset = "captures";
    p = await navigate();
    check(p, ids.slice(0, 20), 43);
    verify();
    for (const role of ["student", "coach", "organization"]) {
        await login(
            role,
            role === "organization"
                ? process.env.BROWSER_ORGANIZATION_PHONE
                : undefined,
        );
        assert.equal(await status(route), 403);
        assert.equal(await status(route + "/export"), 403);
        if (role === "student")
            assert.equal(
                await status("/learning/" + config.enrollments[0]),
                200,
            );
        verify();
    }
    await login("student", "09121234564");
    assert.equal(await status("/learning/" + config.enrollments[1]), 403);
    verify();
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            synthetic_users: 7,
            captured_software_records: 43,
            captured_amount_rial: 43000,
            completed_synthetic_refund_amount_rial: 1000,
            net_cash_flow_rial: 42000,
            uncaptured_attempt_excluded: true,
            approved_refund_excluded: true,
            frozen_pending_enrollment_and_unallocated_mismatches_preserved: true,
            pages: [20, 20, 3],
            CSV_capture43_refund1_enrollment2_empty_and_formula_escape: true,
            live_Jalali_period_filter: true,
            old_audits_preserved: initial.audits.length,
            new_view_audits: expected.filter((e) =>
                e.action.endsWith(".viewed"),
            ).length,
            new_export_audits: expected.filter((e) =>
                e.action.endsWith(".exported"),
            ).length,
            independent_hashes: 28,
            roles_GET_export403: 3,
            free_learning200_pending_learning403: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_gateway_bank_transfers_or_credentials: false,
            no_migration_reset_or_deadline_changes: true,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
