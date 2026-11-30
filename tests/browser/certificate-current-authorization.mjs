import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const phase = process.env.BROWSER_CERTIFICATE_PHASE || "109";
assert(
    ["109", "110"].includes(phase),
    "Explicitly owned certificate fixture phases only",
);
const ownedPath = (suffix) => `/tmp/kardorost-phase${phase}${suffix}`;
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
    new URL(base).port === (phase === "109" ? "8058" : "8059") &&
        process.env.DB_DATABASE ===
            ownedPath("-certificate-auth-browser.sqlite") &&
        process.env.BROWSER_PHP_BINARY,
    "Owned six-user certificate authorization fixture only",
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
        await evaluate("document.fonts.ready");
        assert(
            await evaluate(
                "Array.from(document.querySelectorAll('[data-certificate-visibility] input[type=checkbox]')).every(input=>{const r=input.getBoundingClientRect();return r.width>=16&&r.width<=20&&r.height>=16&&r.height<=20&&input.closest('label.check-label')})",
            ),
            "Visibility checkbox keeps its compact teal control and clickable label " +
                width,
        );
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
async function screenshot(
    path,
    reload = true,
    focus = "[data-issued-certificate]",
) {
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

try {
    const config = JSON.parse(
        readFileSync(ownedPath("-browser-config.json"), "utf8"),
    );
    const code =
        String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.default')!=='sqlite'||config('database.connections.sqlite.database')!=='/tmp/kardorost-phase109-certificate-auth-browser.sqlite'||\App\Models\User::count()!==6||\App\Models\Course::sole()->slug!=='software-certificate-auth109')throw new RuntimeException('Owned phase109 fixture only');$config=json_decode(file_get_contents('/tmp/kardorost-phase109-browser-config.json'),true);$ind=[];foreach(array_keys($config['independent'])as$t)$ind[$t]=hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));$hash=fn($t)=>hash('sha256',json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR));$c=\App\Models\CourseCertificate::first();echo json_encode(['independent'=>$ind,'policy'=>\App\Models\CertificatePolicy::first()?->toArray(),'requests'=>\App\Models\CertificateRequest::orderBy('id')->get()->toArray(),'certificate'=>$c?->toArray(),'frozen_certificate'=>$c?hash('sha256',json_encode($c->only('enrollment_id','certificate_request_id','serial','verification_token','definition','evidence','issued_by','issued_at'),JSON_THROW_ON_ERROR)):null,'users'=>\App\Models\User::orderBy('id')->get()->map(fn($u)=>['id'=>$u->id,'revision'=>$u->access_revision,'roles'=>$u->roles()->orderBy('key')->pluck('key')->all()])->all(),'events'=>\App\Models\CertificateVisibilityEvent::orderBy('id')->get()->toArray(),'hashes'=>array_map($hash,['certificate_policies','certificate_requests','course_certificates','certificate_visibility_events','notifications']),'audit_hash'=>hash('sha256',json_encode(\App\Models\AuditEvent::where('action','like','certificate.%')->orderBy('id')->get()->toArray(),JSON_THROW_ON_ERROR))],JSON_THROW_ON_ERROR);`
            .replaceAll("phase109", "phase" + phase)
            .replaceAll(
                "software-certificate-auth109",
                "software-certificate-auth" + phase,
            );
    function state() {
        const result = JSON.parse(
            execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
                encoding: "utf8",
                env: {
                    ...process.env,
                    DB_CONNECTION: "sqlite",
                    SMS_DRIVER: "disabled",
                },
            }),
        );
        assert(
            JSON.stringify(result.independent) ===
                JSON.stringify(config.independent),
            "Sixteen independent learning, enrollment, course and financial table hashes remain unchanged",
        );
        return result;
    }
    async function mutation(path, payload, method = "POST") {
        lease();
        return evaluate(
            `(async()=>{const r=await fetch(${JSON.stringify(path)},{method:${JSON.stringify(method)},headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(${JSON.stringify(payload)})});await r.text();return r.status})()`,
        );
    }
    const enrollment = "/certificates/enrollments/" + config.enrollment_id;
    const checkpoint = ownedPath("-browser-completed.json");
    let current = state();
    const readonly =
        current.certificate?.status === "revoked" &&
        current.certificate?.revision === 4 &&
        current.users[0].roles.join() === "student" &&
        current.users[2].roles.join() === "admin";
    const initial = current;
    async function changeRole(index, role) {
        const before = state();
        if (before.users[index].roles.join() === role) return;
        await login("admin", "989121234564");
        await goto("/admin/users?user_id=" + config.users[index]);
        await click('[data-user-id="' + config.users[index] + '"] button');
        await until("!!document.querySelector('[data-testid=user-access]')");
        for (const key of ["student", "coach", "org_admin", "admin"]) {
            const selector = "[name=access_" + key + "]";
            if (
                (await evaluate(
                    `document.querySelector(${JSON.stringify(selector)}).checked`,
                )) !==
                (key === role)
            )
                await click(selector);
        }
        await submit("[data-testid=user-access]");
        await until("!document.querySelector('[data-testid=user-access]')");
        const after = state();
        assert.equal(after.users[index].roles.join(), role);
        assert.equal(
            after.users[index].revision,
            before.users[index].revision + 1,
        );
        assert(
            JSON.stringify(after.hashes) === JSON.stringify(before.hashes),
            "Role UI does not rewrite certificate history or consent",
        );
    }
    async function owner() {
        await login(
            state().users[0].roles[0] === "org_admin"
                ? "organization"
                : "student",
            "989121234560",
        );
        await goto(enrollment);
    }
    async function request() {
        await owner();
        await until("!!document.querySelector('[data-certificate-request]')");
        await click("[data-certificate-request] input[type=checkbox]");
        await submit("[data-certificate-request]");
        await until("!!document.querySelector('[data-withdraw-request]')");
    }
    if (!readonly) {
        if (!current.policy) {
            await login("admin");
            await goto("/admin/certificate-policies");
            await click("details summary");
            await click("[name=certificate_enabled]");
            await fill(
                "[name=certificate_title]",
                "گواهی صرفاً آزمایشی۱۰۹ — بدون اعتبار رسمی",
            );
            await fill(
                "[name=certificate_issuer]",
                "صادرکننده ساختگی نرم‌افزار۱۰۹ — بدون اعتبار رسمی",
            );
            await click("[name=lesson_ids]");
            await click("[name=certificate_policy_reviewed]");
            await submit("[data-certificate-policy]");
            await networkIdle();
            assert.equal(state().policy?.revision, 1);
        }
        current = state();
        if (current.requests.length === 0) await request();
        current = state();
        if (
            current.requests.length === 1 &&
            current.requests[0].status === "pending"
        ) {
            const original = current.requests[0];
            await changeRole(0, "org_admin");
            await owner();
            assert(
                !(await evaluate(
                    "!!document.querySelector('[data-certificate-request]')",
                )),
            );
            await click('[data-withdraw-request="' + original.id + '"]');
            await until("!document.querySelector('[data-withdraw-request]')");
            const withdrawn = state().requests[0];
            assert.equal(withdrawn.status, "withdrawn");
            assert.equal(
                withdrawn.public_consent_at,
                original.public_consent_at,
            );
            assert(
                JSON.stringify(withdrawn.definition) ===
                    JSON.stringify(original.definition),
            );
        }
        current = state();
        if (
            current.requests.length === 1 &&
            current.requests[0].status === "withdrawn"
        ) {
            await changeRole(0, "student");
            await request();
        }
        current = state();
        if (!current.certificate) {
            assert.equal(current.requests.length, 2);
            await login("admin");
            await goto("/admin/certificates");
            const selector =
                '[data-certificate-review="' + current.requests[1].id + '"]';
            await fill(
                selector + " textarea",
                "فقط شواهد ساختگی نرم‌افزار۱۰۹ بررسی شد؛ این گواهی اعتبار رسمی ندارد.",
            );
            await click(selector + " input[type=checkbox]");
            await responsive();
            await screenshot(
                ownedPath("-certificate-review-mobile.png"),
                false,
                selector,
            );
            await submit(selector);
            await networkIdle();
            assert.equal(state().certificate?.status, "issued");
        }
        current = state();
        const frozen = current.frozen_certificate;
        if (current.certificate.revision === 1) {
            await changeRole(0, "org_admin");
            await owner();
            await click("[name=certificate_public_enabled]");
            await submit("[data-certificate-visibility]");
            await networkIdle();
            assert.equal(state().certificate.revision, 2);
            assert.equal(state().certificate.public_enabled, false);
        }
        current = state();
        if (current.certificate.revision === 2) {
            const verify =
                "/verify/certificates/" +
                current.certificate.verification_token;
            await login("student", "989121234565");
            assert.equal(await status(verify), 404);
            await changeRole(2, "student");
            await login("student", "989121234562");
            const before = state();
            for (const path of [
                "/admin/certificate-policies",
                "/admin/certificates",
            ])
                assert.equal(await status(path), 403);
            assert.equal(
                await mutation(
                    "/admin/cohorts/" +
                        config.cohort_id +
                        "/certificate-policy",
                    { revision: 1, enabled: false },
                    "PATCH",
                ),
                403,
            );
            assert.equal(
                await mutation(
                    "/admin/certificate-requests/" +
                        current.requests[1].id +
                        "/review",
                    {
                        revision: 1,
                        action: "issue",
                        note: "Software-only replay109",
                        reviewed: true,
                    },
                ),
                403,
            );
            assert.equal(
                await mutation(
                    "/admin/certificates/" + current.certificate.id + "/revoke",
                    { revision: 2, reason: "Software-only denied109" },
                ),
                403,
            );
            assert.equal(await status(verify), 404);
            assert(
                JSON.stringify(state()) === JSON.stringify(before),
                "Revoked admin role cannot read private certificate or mutate/replay",
            );
            await changeRole(2, "admin");
            await login("admin");
            assert.equal(await status(verify), 200);
            const beforeReplay = state();
            assert.equal(
                await mutation(
                    "/admin/certificate-requests/" +
                        current.requests[1].id +
                        "/review",
                    {
                        revision: 1,
                        action: "issue",
                        note: "Software-only historical replay109",
                        reviewed: true,
                    },
                ),
                200,
            );
            assert(
                JSON.stringify(state()) === JSON.stringify(beforeReplay),
                "Issued replay preserves document, request, notification, consent and audit",
            );
            await owner();
            assert.equal(await status(verify), 200);
            await click("[name=certificate_public_enabled]");
            await click("[name=certificate_public_consent]");
            await submit("[data-certificate-visibility]");
            await networkIdle();
            assert.equal(state().certificate.revision, 3);
        }
        current = state();
        if (current.certificate.revision === 3) {
            await login("admin");
            await goto("/admin/certificates?status=issued");
            const selector =
                '[data-certificate-revoke="' + current.certificate.id + '"]';
            await evaluate(
                `document.querySelector(${JSON.stringify(selector)}).closest('details').open=true`,
            );
            await fill(
                selector + " textarea",
                "علت خصوصی ساختگی۱۰۹ برای آزمون ابطال؛ هیچ اعتبار رسمی واقعی وجود ندارد.",
            );
            await submit(selector);
            await networkIdle();
            assert.equal(state().certificate.revision, 4);
        }
        assert.equal(
            state().frozen_certificate,
            frozen,
            "Original issued serial, token, policy, facts, evidence and issuance time preserved",
        );
        await changeRole(0, "student");
        await changeRole(2, "admin");
    }
    current = state();
    assert.equal(current.policy.revision, 1);
    assert.equal(current.requests.length, 2);
    assert.deepEqual(
        current.requests.map((r) => r.status),
        ["withdrawn", "issued"],
    );
    assert.equal(current.certificate.status, "revoked");
    assert.equal(current.certificate.revision, 4);
    assert.equal(current.certificate.public_enabled, true);
    assert.equal(current.events.length, 2);
    if (readonly)
        assert(
            JSON.stringify(current) ===
                JSON.stringify(JSON.parse(readFileSync(checkpoint, "utf8"))),
            "Completed source/consent/history hashes remain exactly unchanged",
        );
    const completed = current;
    const verify =
        "/verify/certificates/" + current.certificate.verification_token;
    await owner();
    await responsive();
    await screenshot(
        ownedPath("-certificate-owner-mobile.png"),
        false,
        "[data-issued-certificate]",
    );
    const invalidRevision = await mutation(
        "/certificates/" + current.certificate.id + "/visibility",
        { revision: 1, enabled: false, public_consent: false },
    );
    assert.equal(invalidRevision, 422);
    for (const [role, phone] of [
        ["coach", "989121234561"],
        ["organization", "989121234563"],
        ["student", "989121234565"],
    ]) {
        await login(role, phone);
        assert.equal(await status("/admin/certificate-policies"), 403);
        assert.equal(await status("/admin/certificates"), 403);
        assert.equal(await status(enrollment), 403);
        assert.equal(
            await mutation(
                "/certificate-requests/" + current.requests[0].id + "/withdraw",
                { revision: 2 },
            ),
            403,
        );
        assert.equal(
            await mutation(
                "/certificates/" + current.certificate.id + "/visibility",
                { revision: 4, enabled: false },
            ),
            403,
        );
    }
    await send("Network.clearBrowserCookies");
    await goto(verify);
    await responsive();
    const publicText = await evaluate("document.body.innerText");
    assert(
        publicText.includes("باطل") && publicText.includes("بدون اعتبار رسمی"),
    );
    assert(
        !publicText.includes("علت خصوصی ساختگی۱۰۹") &&
            !publicText.includes("989121234560"),
        "Public verification excludes private reason/mobile",
    );
    await screenshot(
        ownedPath("-certificate-public-mobile.png"),
        false,
        "main",
    );
    assert.equal(await status(verify), 200);
    assert(
        JSON.stringify(state()) === JSON.stringify(completed),
        "Read-only/rejected operations preserve all source, immutable history, audit and notification rows",
    );
    assert.deepEqual(externalRequests, []);
    assert.deepEqual(exceptions, []);
    if (!readonly) {
        lease();
        await writeFile(checkpoint, JSON.stringify(state()), { mode: 0o600 });
    } else assert(JSON.stringify(initial) === JSON.stringify(state()));
    console.log(
        JSON.stringify({
            result: "passed",
            fixture_phase: Number(phase),
            mode: readonly
                ? "completed_read_only"
                : "positive_and_completed_read_only",
            synthetic_users: 6,
            free_enrollment: 1,
            requests: 2,
            issued_documents: 1,
            withdrawn_request_after_student_role_loss: true,
            private_visibility_after_student_role_loss: true,
            current_admin_role_loss_GET_policy_issue_retry_revoke_refused: true,
            issued_retry_after_recipient_role_loss_preserves_facts_consent_audit_notification: true,
            final_certificate_revision: 4,
            final_status: "revoked",
            renewed_public_consent: true,
            independent_hashes: 16,
            private_reason_and_phone_excluded: true,
            source_history_and_notifications_unchanged: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            actual_funds_or_official_validity: false,
        }),
    );
} finally {
    await send("Page.close");
    socket.close();
}
