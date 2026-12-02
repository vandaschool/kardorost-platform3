import { execFileSync } from "node:child_process";
import { readFileSync } from "node:fs";
import assert from "node:assert/strict";
import { writeFile } from "node:fs/promises";
const base = process.env.BROWSER_BASE_URL;
let password = process.env.BROWSER_PASSWORD;
const fixturePort = "8081";
const fixtureDatabase = "/tmp/kardorost-phase132final-account-browser.sqlite";
const fixtureConfig = "/tmp/kardorost-phase132final-browser-config.json";

assert(
    base &&
        password &&
        process.env.BROWSER_STUDENT_PHONE &&
        process.env.BROWSER_COACH_PHONE,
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
    "Owned phase132 consultation fixture only",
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
                `/tmp/kardorost-phase132-geometry-${crypto.randomUUID()}.png`,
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
                "Array.from(document.querySelectorAll('.page-intro h1, .form-stack label')).every(el=>{const r=document.createRange();r.selectNodeContents(el);return Array.from(r.getClientRects()).every(v=>v.left>=-1&&v.right<=innerWidth+1)})",
            ),
            "Account labels readable " + width,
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
                `/tmp/kardorost-phase132-${process.env.BROWSER_CAPTURE_PREFIX || ""}${name}-mobile.png`,
                Buffer.from(shot.data, "base64"),
                { flag: "wx" },
            );
        }
    }
}

const fixture = JSON.parse(readFileSync(fixtureConfig, "utf8"));
assert.equal(password, fixture.password);
const readonly = process.env.BROWSER_READONLY === "1";
function verify() {
    const code = String.raw`require 'vendor/autoload.php';$app=require 'bootstrap/app.php';$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();if(config('database.connections.sqlite.database')!=='/tmp/kardorost-phase132final-account-browser.sqlite')throw new RuntimeException('Owned fixture only');$c=json_decode(file_get_contents('/tmp/kardorost-phase132final-browser-config.json'),true);foreach($c['independent']as$t=>$expected){$rows=\Illuminate\Support\Facades\DB::table($t)->get()->map(fn($r)=>json_encode($r,JSON_THROW_ON_ERROR))->all();sort($rows);if(hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR))!==$expected)throw new RuntimeException('Independent state changed: '.$t);}$users=\App\Models\User::orderBy('id')->get();if($users->count()!==2)throw new RuntimeException('Extra account');$target=$users[0]->getAttributes();$new=\Illuminate\Support\Facades\Hash::check($c['replacement'],$target['password']);$renamed=$target['name']===$c['name'];if(!$renamed&&$target['name']!==$c['users'][0]['name'])throw new RuntimeException('Unexpected name');if(!$new&&!\Illuminate\Support\Facades\Hash::check($c['password'],$target['password']))throw new RuntimeException('Unexpected password');if($new&&(!$renamed||$target['remember_token']!==null))throw new RuntimeException('Password stage or token mismatch');$prior=$c['users'][0];foreach(['name','password','remember_token','updated_at']as$k){unset($target[$k],$prior[$k]);}if($target!==$prior||$users[1]->getAttributes()!==$c['users'][1])throw new RuntimeException('Account authority or foreign account changed');$audits=json_decode(json_encode(\Illuminate\Support\Facades\DB::table('audit_events')->orderBy('id')->get(),JSON_THROW_ON_ERROR),true);if(array_slice($audits,0,count($c['audits']))!==$c['audits'])throw new RuntimeException('Prior audits changed');$events=array_slice($audits,count($c['audits']));if(count($events)!==($new?1:0)||($new&&($events[0]['action']!=='password.changed'||$events[0]['actor_id']!==$users[0]->id)))throw new RuntimeException('Unexpected password audit');$f=[];foreach(\Illuminate\Support\Facades\Storage::disk('learning')->allFiles()as$p)$f[$p]=hash('sha256',\Illuminate\Support\Facades\Storage::disk('learning')->get($p));ksort($f);if($f!==$c['private_files'])throw new RuntimeException('Private files changed');echo json_encode(['independent_hashes'=>count($c['independent']),'private_files'=>count($f),'name_updated'=>$renamed,'password_updated'=>$new,'password_audits'=>count($events),'target_sessions'=>\Illuminate\Support\Facades\DB::table('sessions')->where('user_id',$users[0]->id)->count(),'foreign_sessions'=>\Illuminate\Support\Facades\DB::table('sessions')->where('user_id',$users[1]->id)->count()]);`;
    return JSON.parse(
        execFileSync(process.env.BROWSER_PHP_BINARY, ["-r", code], {
            cwd: process.cwd(),
            env: { ...process.env, DB_CONNECTION: "sqlite" },
            encoding: "utf8",
        }),
    );
}
async function cookie() {
    const r = await send("Network.getCookies", { urls: [base] });
    return r.cookies.map((c) => c.name + "=" + c.value).join("; ");
}
async function cookieStatus(value) {
    lease();
    const r = await fetch(base + "/account", {
        headers: { Cookie: value, Accept: "text/html" },
        redirect: "manual",
    });
    await r.text();
    return { status: r.status, location: r.headers.get("location") };
}
try {
    const initial = verify();
    await send("Emulation.setTimezoneOverride", {
        timezoneId: "America/New_York",
    });
    let foreign, old;
    if (!readonly) {
        assert.equal(initial.name_updated, false);
        assert.equal(initial.password_updated, false);
        assert.equal(initial.password_audits, 0);
        await login("coach");
        await goto("/account");
        foreign = await cookie();
        await login("student");
        await goto("/account");
        old = await cookie();
        await login("student");
        await goto("/account");
        assert.notEqual(await cookie(), old);
        assert.equal(verify().target_sessions, 2);
        assert.equal(verify().foreign_sessions, 1);
        await responsive(".page-intro", "account-before");
        await fill("input[autocomplete=name]", fixture.name);
        await submit("form");
        await until("document.body.innerText.includes('نام شما به‌روز شد.')");
        await goto("/account");
        assert.equal((await props()).auth.user.name, fixture.name);
        assert.equal(verify().name_updated, true);
        assert.equal(verify().password_updated, false);
        await fill("input[autocomplete=current-password]", fixture.password);
        await fill(
            "form label:nth-of-type(2) input[autocomplete=new-password]",
            fixture.replacement,
        );
        await fill(
            "form label:nth-of-type(3) input[autocomplete=new-password]",
            fixture.replacement,
        );
        lease();
        await evaluate("document.querySelectorAll('form')[1].requestSubmit()");
        await until(
            "document.body.innerText.includes('رمز عبور تغییر کرد و نشست‌های دیگر بسته شدند.')",
        );
        await networkIdle();
        assert.equal(
            await evaluate(
                "Array.from(document.querySelectorAll('input[type=password]')).every(e=>e.value==='')",
            ),
            true,
        );
        await goto("/account");
        const after = verify();
        assert.equal(after.password_updated, true);
        assert.equal(after.password_audits, 1);
        assert.equal(after.target_sessions, 1);
        assert.equal(after.foreign_sessions, 1);
        const denied = await cookieStatus(old);
        assert([302, 303].includes(denied.status));
        assert.equal(new URL(denied.location, base).pathname, "/login");
        assert.equal((await cookieStatus(foreign)).status, 200);
        lease();
        await evaluate(
            "Array.from(document.querySelectorAll('button')).find(b=>b.innerText.includes('خروج از حساب')).click()",
        );
        await until(
            "location.pathname==='/login' && !!document.querySelector('input[name=password]')",
        );
        await networkIdle();
        await fill("[name=phone]", process.env.BROWSER_STUDENT_PHONE);
        await fill("[name=password]", fixture.password);
        await submit("form");
        await until(
            "document.body.innerText.includes('شماره موبایل یا رمز عبور درست نیست.')",
        );
        assert.equal(await evaluate("location.pathname"), "/login");
        password = fixture.replacement;
        await login("student");
    } else {
        assert.equal(initial.password_updated, true);
        password = fixture.replacement;
        await login("student");
    }
    await goto("/account");
    assert.equal((await props()).auth.user.name, fixture.name);
    assert.equal(await evaluate("!!window.accountMutationInjected"), false);
    await responsive(".page-intro", "account-after");
    const result = verify();
    assert.equal(result.name_updated, true);
    assert.equal(result.password_updated, true);
    assert.equal(result.password_audits, 1);
    assert.equal(externalRequests.length, 0);
    assert.deepEqual(exceptions, []);
    console.log(
        JSON.stringify({
            result: "passed",
            readonly,
            ...result,
            actual_name_form_this_run: !readonly,
            actual_password_form_this_run: !readonly,
            other_target_database_session_removed_this_run: !readonly,
            foreign_real_session_retained_this_run: !readonly,
            current_authenticated_session_retained_this_run: !readonly,
            old_cookie_denied_this_run: !readonly,
            old_password_login_rejected_this_run: !readonly,
            new_password_login_passed: true,
            form_passwords_cleared_after_success: !readonly,
            literal_name_script_safe: true,
            viewports: [320, 390, 768, 1440],
            external_requests: 0,
            screenshots: readonly ? 1 : 2,
            no_created_enrollment_payment_progress_or_credential: true,
        }),
    );
} finally {
    await fetch("http://127.0.0.1:9222/json/close/" + target.id);
    socket.close();
}
