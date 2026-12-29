// Only run on the synthetic host from host.sh.
const { chromium } = require('playwright-core');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const crypto = require('node:crypto');
const origin = 'https://webmail.example.test';
const settings = origin + '/?_task=settings&_action=plugin.twofactor_gauthenticator';
const otp = secret => execFileSync('php', ['-r',
    'require "plugins/twofactor_gauthenticator/PHPGangsta/GoogleAuthenticator.php"; echo (new PHPGangsta_GoogleAuthenticator)->getCode(trim(stream_get_contents(STDIN)));'
], {input:secret, encoding:'utf8'});

(async function test() {
    const browser = await chromium.launch({channel:'chrome', args:['--no-proxy-server']});
    const context = await browser.newContext({ignoreHTTPSErrors:true, locale:'en-US'});
    const page = await context.newPage();
    page.setDefaultTimeout(9000);
    page.on('pageerror', e => console.error('Browser error:', e.name, e.message.slice(0,120)));
    page.on('response', r => {
        if (r.status() >= 400) console.log(r.status(), new URL(r.url()).pathname);
    });
    const cdp = await context.newCDPSession(page);
    await cdp.send('WebAuthn.enable');
    const add = () => cdp.send('WebAuthn.addVirtualAuthenticator', {options:{
        protocol:'ctap2', transport:'internal', hasResidentKey:true, hasUserVerification:true,
        isUserVerified:true, automaticPresenceSimulation:true
    }});
    const first = await add();
    const callback = require('node:http').createServer((_request, response) => {
        response.writeHead(200, {'Content-Type':'text/plain'});
        response.end('Approved');
    });
    await new Promise(resolve => callback.listen(0, '127.0.0.1', resolve));
    const click = name => page.getByRole('button',{name,exact:true}).click();
    const login = async target => {
        await context.clearCookies();
        await page.goto(target);
        await page.fill('#rcmloginuser','pilot@example.test');
        await page.fill('#rcmloginpwd','fixture-only');
        await page.click('#rcmloginsubmit');
    };
    try {
        await login(settings);
        await page.goto(settings);
        await click('Enable Authenticator');
        const secret = await page.locator('#rc-security code').innerText();
        await page.fill('.rc-entry',otp(secret));
        await click('Verify');
        await page.waitForSelector('#rc-security code:nth-of-type(4)');
        const recovery = await page.locator('#rc-security code').first().innerText();
        await click('Add passkey');
        await page.fill('.rc-entry','Laptop');
        await click('Add passkey');
        await page.waitForSelector('.rc-key');
        console.log('OK registration');
        await login(origin);
        await page.waitForURL(/_task=mail/);
        console.log('OK automatic passkey login');
        await page.goto(settings);
        await click('Rename');
        await page.fill('.rc-entry','Desktop');
        await click('Rename');
        await page.getByText('Desktop',{exact:true}).waitFor();
        await cdp.send('WebAuthn.removeVirtualAuthenticator',first);
        const second = await add();
        await click('Add passkey');
        await page.fill('.rc-entry','Phone');
        await click('Add passkey');
        await page.locator('.rc-key').nth(1).waitFor();
        page.once('dialog', d=>d.accept());
        // Both keys can share a creation second, so order is not an identity.
        await page.locator('.rc-key').filter({hasText:'Desktop'}).getByText('Remove').click();
        await page.waitForFunction(()=>document.querySelectorAll('.rc-key').length===1);
        await page.locator('.rc-key').getByText('Phone',{exact:true}).waitFor();
        console.log('OK multiple credentials and removal');
        const redirect = 'http://127.0.0.1:' + callback.address().port + '/callback';
        const client = await context.request.post(origin+'/oauth/register',
            {data:{redirect_uris:[redirect], client_name:'Browser fixture'}});
        assert.equal(client.status(),201);
        const verifier = crypto.randomBytes(32).toString('base64url');
        const query = new URLSearchParams({response_type:'code',client_id:(await client.json()).client_id,
            redirect_uri:redirect,resource:origin+'/mcp/abeon',scope:'mail.read',state:'test',
            code_challenge_method:'S256',code_challenge:crypto.createHash('sha256').update(verifier).digest('base64url')});
        await login(origin+'/oauth/authorize?'+query);
        await page.waitForSelector('#mcp-grant');
        await page.click('button[value=approve]');
        await page.waitForURL(redirect+'**');
        const code = new URL(page.url()).searchParams.get('code');
        assert.ok(code);
        const token = await context.request.post(origin+'/oauth/token', {form:{
            grant_type:'authorization_code', client_id:query.get('client_id'), code, code_verifier:verifier,
            redirect_uri:redirect, resource:origin+'/mcp/abeon'
        }});
        assert.equal(token.status(),200);
        assert.equal((await token.json()).scope, 'mail.read');
        console.log('OK OAuth consent after WebAuthn');
        await cdp.send('WebAuthn.setAutomaticPresenceSimulation', {authenticatorId:second.authenticatorId,enabled:false});
        await page.setViewportSize({width:375,height:720});
        await login(origin);
        await click('Use Authenticator instead');
        assert.equal(await page.locator('#passkey-login').count(),0);
        await page.fill('.rc-entry',otp(secret));
        await page.waitForURL(/_task=mail/);
        await login(origin);
        await click('Use Authenticator instead');
        await click('Use a recovery code');
        await page.fill('.rc-entry',recovery);
        await click('Verify');
        await page.waitForURL(/_task=mail/);
        await page.goto(origin+'/oauth/authorize?'+query);
        await page.waitForSelector('#passkey-login');
        assert.equal(await page.locator('#mcp-grant').count(),0);
        console.log('OK TOTP, recovery and step-up on mobile');
    } catch (e) {
        console.error('Browser test failed',e.name,e.stack.split('\n').filter(l=>l.includes('browser.js:')).slice(-2),
            await page.evaluate(()=>[document.title,document.querySelector('.rc-status')?.textContent,
                document.querySelector('#message')?.textContent.slice(0,100),document.querySelector('body')?.className]));
        process.exitCode = 1;
    } finally { callback.close(); await browser.close(); }
})().catch(err=>{console.error(err.name);process.exitCode=1;});
