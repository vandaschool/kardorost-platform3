import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
const password = process.env.BROWSER_PASSWORD;
const fixturePort = "8078";
const fixtureDatabase =
    "/tmp/kardorost-phase130-coach-next-consultation-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase130-browser-config.json";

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
    "Owned phase130 consultation fixture only",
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
                `/tmp/kardorost-phase130-geometry-${crypto.randomUUID()}.png`,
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
                "Array.from(document.querySelectorAll('[data-next-consultation-title], [data-next-session-title], [data-assignment-deadline-title], .consultation-card h3, .consultation-card .preserve-lines')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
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
                `/tmp/kardorost-phase130-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert.equal(password, fixture.password);
const readonly = process.env.BROWSER_READONLY === "1";
const php = process.env.BROWSER_PHP_BINARY;
const env = {
    ...process.env,
    DB_CONNECTION: "sqlite",
    SMS_DRIVER: "disabled",
    ZIBAL_ENABLED: "false",
};
const reason = "لغو صرفاً آزمایشی۱۳۰ برای بررسی کارت خانه";
function verify() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase130-coach-next-consultation-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase130-browser-config.json'),true);$hashes=[];foreach($c['independent']as$t=>$expected){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);$hashes[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));}if($hashes!==$c['independent'])throw new RuntimeException('Independent business state changed');$current=[];foreach(array_keys($c['mutable_before'])as$t)$current[$t]=json_decode(json_encode(\Illuminate\Support\Facades\DB::table($t)->orderBy('id')->get()->all(),JSON_THROW_ON_ERROR),true);$target=collect($current['consultations'])->firstWhere('id',$c['target']);$cancelled=$target['status']==='cancelled';if(!$cancelled&&$target['status']!=='confirmed')throw new RuntimeException('Unexpected booking state');foreach(['consultations','consultation_slots']as$t){if(count($current[$t])!==count($c['mutable_before'][$t]))throw new RuntimeException('Booking or slot added/removed');$map=array_column($current[$t],null,'id');foreach($c['mutable_before'][$t]as$old){$actual=$map[$old['id']];$changed=$cancelled&&$old['id']===($t==='consultations'?$c['target']:$c['target_slot']);if($changed){$allowed=$t==='consultations'?['status','version','cancellation_reason','cancelled_by','cancelled_at','updated_at']:['booked','updated_at'];foreach($allowed as$key){unset($old[$key],$actual[$key]);}}if($actual!==$old)throw new RuntimeException('Original booking/slot history changed');}}$events=array_slice($current['audit_events'],count($c['mutable_before']['audit_events']));if(array_slice($current['audit_events'],0,count($c['mutable_before']['audit_events']))!==$c['mutable_before']['audit_events']||count($events)!==($cancelled?1:0))throw new RuntimeException('Audit prefix or count mismatch');$initialNotifications=array_column($c['mutable_before']['notifications'],null,'id');$allNotifications=array_column($current['notifications'],null,'id');foreach($initialNotifications as$id=>$old){if(($allNotifications[$id]??null)!==$old)throw new RuntimeException('Previous notification changed');}$newNotifications=array_values(array_diff_key($allNotifications,$initialNotifications));if(count($newNotifications)!==($cancelled?2:0))throw new RuntimeException('Only expected two cancellation notifications allowed');if($cancelled){$slot=collect($current['consultation_slots'])->firstWhere('id',$c['target_slot']);if($target['version']!==2||$target['cancelled_by']!==$c['users'][1]||$target['cancellation_reason']!=='لغو صرفاً آزمایشی۱۳۰ برای بررسی کارت خانه'||!$target['cancelled_at']||(bool)$slot['booked']||$events[0]['action']!=='consultation.cancel'||$events[0]['actor_id']!==$c['users'][1]||$events[0]['subject_id']!==$c['target'])throw new RuntimeException('Actual cancellation mismatch');$recipients=[];foreach($newNotifications as$n){$data=json_decode($n['data'],true);if($n['type']!==\App\Notifications\ConsultationChanged::class||$data['title']!=='وضعیت جلسه مشاوره تغییر کرد'||$n['read_at']!==null||parse_url($data['url'],PHP_URL_PATH)!=='/consultations')throw new RuntimeException('Unexpected notification');$recipients[]=$n['notifiable_id'];}sort($recipients);$expected=[$c['users'][0],$c['users'][1]];sort($expected);if($recipients!==$expected)throw new RuntimeException('Wrong cancellation recipients');}$files=[];foreach(\Illuminate\Support\Facades\Storage::disk('learning')->allFiles()as$f)$files[$f]=hash('sha256',\Illuminate\Support\Facades\Storage::disk('learning')->get($f));ksort($files);if($files!==$c['private_files'])throw new RuntimeException('Previous private files changed');$whole=[];foreach($current as$t=>$rows)$whole[$t]=hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));echo json_encode(['cancelled'=>$cancelled,'independent_hashes'=>count($hashes),'private_files'=>count($files),'old_audits_preserved'=>count($c['mutable_before']['audit_events']),'old_notifications_preserved'=>count($initialNotifications),'new_audits'=>count($events),'new_notifications'=>count($newNotifications),'whole_mutable_hashes'=>$whole]);`;
    return JSON.parse(
        execFileSync(php, ["-r", code], {
            cwd: process.cwd(),
            env,
            encoding: "utf8",
        }),
    );
}
async function home(expected) {
    await goto("/coach");
    const p = await props();
    const card = p.next_consultation;
    assert.equal(card.id, expected);
    assert.equal(Object.keys(card).length, 7);
    assert.equal(
        card.url,
        `/consultations?view=coach&focus=${expected}#consultation-${expected}`,
    );
    assert.equal(card.ongoing, false);
    assert.equal(typeof card.student_name, "string");
    assert(
        await evaluate(
            `document.querySelector('[data-coach-next-consultation]').textContent.includes(${JSON.stringify(card.student_name)})`,
        ),
    );
    assert.equal(p.stats.courses, 2);
    const text = JSON.stringify(p);
    for (const secret of [
        "SOFTWARE-ONLY-PRIVATE-TOPIC-130",
        "PRIVATE-SOFTWARE-CLASS-130",
        "PRIVATE-RECORDING-130",
        "https://meet.google.com/abc-defg-hij",
    ])
        assert(!text.includes(secret));
    assert.equal(
        await evaluate(
            "!!window.nextConsultationInjected || !!window.coachConsultationInjected",
        ),
        false,
    );
    const expectedDate = new Intl.DateTimeFormat("fa-IR", {
        dateStyle: "medium",
        timeStyle: "short",
        timeZone: "Asia/Tehran",
    }).format(new Date(card.starts_at));
    assert(
        await evaluate(
            `document.querySelector('[data-coach-next-consultation]').textContent.includes(${JSON.stringify(expectedDate)})`,
        ),
    );
    return card;
}
const initial = verify();
try {
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    await login("coach");
    if (!readonly) {
        assert.equal(
            initial.cancelled,
            false,
            "Completed fixture must use BROWSER_READONLY=1",
        );
        await home(fixture.target);
        await responsive("[data-coach-next-consultation]", "next-consultation");
        lease();
        await evaluate(
            `document.querySelector('[data-next-consultation-link]').click()`,
        );
        await until(
            `location.pathname==='/consultations' && new URL(location.href).searchParams.get('focus')==='${fixture.target}' && !!document.querySelector('#consultation-${fixture.target}.reminder-focused')`,
        );
        await networkIdle();
        await goto(
            `/consultations?view=coach&focus=${fixture.target}#consultation-${fixture.target}`,
        );
        const focused = await props();
        assert.equal(focused.bookings.total, 1);
        assert.equal(focused.bookings.data[0].id, fixture.target);
        assert.equal(focused.bookings.data[0].can_join, false);
        assert.equal(
            await evaluate(
                "!!window.nextConsultationInjected || !!window.coachConsultationInjected",
            ),
            false,
        );
        await fill(`#consultation-${fixture.target} form textarea`, reason);
        await responsive("#consultation-" + fixture.target, "cancel-form");
        await submit(`#consultation-${fixture.target} form`);
        await until(
            `!document.querySelector('#consultation-${fixture.target} form') && document.querySelector('#consultation-${fixture.target}').textContent.includes('لغوشده')`,
        );
        await networkIdle();
        assert.equal(verify().cancelled, true);
    } else assert.equal(initial.cancelled, true);
    const after = verify();
    await home(fixture.next_target);
    await responsive("[data-coach-next-consultation]", "next-after-cancel");
    await login("coach", process.env.BROWSER_OTHER_COACH_PHONE);
    await goto("/coach");
    assert.equal((await props()).next_consultation.id, fixture.foreign);
    await login("coach", process.env.BROWSER_ZERO_COACH_PHONE);
    await goto("/coach");
    const empty = await props();
    assert.equal(empty.next_consultation, null);
    assert.equal(empty.stats.courses, 0);
    assert.equal(
        await evaluate(
            `!!document.querySelector('[data-coach-next-consultation]')`,
        ),
        false,
    );
    for (const role of ["student", "admin", "org_admin"]) {
        await login(role);
        if (role === "student") {
            await goto("/student");
            assert.equal(
                (await props()).next_consultation.id,
                fixture.next_target,
            );
        }
        assert.equal(await status("/coach"), 403);
    }
    assert.deepEqual(verify(), after);
    if (readonly) assert.deepEqual(after, initial);
    assert.deepEqual(exceptions, []);
    assert.deepEqual(externalRequests, []);
    console.log(
        JSON.stringify({
            result: "passed",
            readonly,
            independent_hashes: after.independent_hashes,
            prior_private_files_preserved: after.private_files,
            old_audits_preserved: after.old_audits_preserved,
            old_notifications_preserved: after.old_notifications_preserved,
            actual_cancel_audits: after.new_audits,
            actual_cancel_notifications: after.new_notifications,
            actual_cancellation_this_run: !readonly,
            readonly_whole_mutable_hashes: readonly ? 4 : null,
            initial_confirmed_consultation_outside_page_one_checked_this_run:
                !readonly,
            actual_internal_Link_and_cancel_form_checked_this_run: !readonly,
            next_confirmed_replaces_cancelled: true,
            other_owner_only_own_next_booking: true,
            zero_no_fake_cards: true,
            other_roles403: 3,
            seven_field_DTO: true,
            no_private_topics_summaries_financial_or_meeting_URLs: true,
            course_directory_retained: true,
            student_card_tracks_coach_cancellation: true,
            tehran_dates_in_new_york_browser: true,
            literal_counterparty_scripts_safe: true,
            external_requests: 0,
            viewports: [320, 390, 768, 1440],
            screenshots: readonly ? 1 : 3,
            no_learning_completion_payments_or_credentials_created: true,
        }),
    );
} finally {
    socket.close();
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
}
