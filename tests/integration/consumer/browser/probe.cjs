const {join} = require('node:path');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {createHash} = require('node:crypto');
const [tools,origin,adapter,phase,evidence] = process.argv.slice(2);
const {chromium} = require(join(tools,'node_modules/playwright-core'));
let checkpoint='launch';
(async()=>{
 const browser=await chromium.launch({executablePath:process.env.MOONTRAIL_CHROME??'/usr/bin/google-chrome',headless:true,args:['--disable-background-networking','--disable-component-update','--disable-domain-reliability','--no-first-run','--disable-sync']});
 try {
  const context=await browser.newContext({viewport:{width:1280,height:900}});
  await context.route('**/*',route=>route.request().url().startsWith(origin+'/')?route.continue():route.abort());
  const page=await context.newPage();
  const errors=[]; const consoleLeaks=[]; const consoleExceptions=[]; const networkLeaks=[]; const assets=new Set(); const controls=[];
  const pending=[];
  const observe=(page)=>{
  page.on('response',r=>{if(r.url().startsWith(origin+'/')&&/\.(?:css|js)(?:\?|$)/.test(r.url())&&r.ok()) assets.add(new URL(r.url()).pathname); if(r.url().startsWith(origin+'/')&&!/\.(?:css|js|png|svg|woff2?)(?:\?|$)/.test(r.url())) pending.push(r.text().then(text=>{if(/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(text))networkLeaks.push(new URL(r.url()).pathname)}).catch(()=>{}));});
  page.on('pageerror',err=>{errors.push(err.name);console.log('browser exception',err.name);});
  page.on('console',message=>{const value=message.text();if(/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(value))consoleLeaks.push(message.type());if(/(?:Alpine Expression Error|Uncaught (?:TypeError|ReferenceError|SyntaxError)|Unhandled Promise Rejection)/i.test(value))consoleExceptions.push(message.type());});
  };
  observe(page);
  checkpoint='authentication';
  const login=async(role='admin')=>{
   await page.goto(origin+(adapter==='moonshine'?'/admin/login':'/q1c/login'));
   await page.locator(adapter==='moonshine'?'input[name=username]':'input[name=email]').fill(role+'@example.test');
   await page.locator('input[name=password]').fill('synthetic-only-password');
   await page.locator('form').first().locator('[type=submit]').first().click();
   await page.waitForLoadState('networkidle');
  };
  const state=async()=>{const r=await page.request.get(origin+'/q1c/state',{headers:{Accept:'application/json'}});assert.equal(r.status(),200,'authenticated synthetic state '+phase);return await r.json()};
  const checkPrivate=async()=>{assert.equal(/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await page.content()),false,'protected/denied sentinel in actual DOM')};
  const get=async(path)=>{const r=await page.request.get(origin+path,{headers:{Accept:'application/json'},maxRedirects:0});assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await r.text()));return r};
  const post=async(path,data,csrf=true)=>page.request.post(origin+path,{data,headers:{Accept:'application/json',...(csrf?{'X-CSRF-TOKEN':s.csrf}:{})},maxRedirects:0});
  const checked=async(path,data,expected,csrf=true)=>{const r=await post(path,data,csrf);assert(expected.includes(r.status()),path+' expected '+expected.join('/')+' got '+r.status());assert.equal(/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await r.text()),false,'protected sentinel in response');controls.push({path,status:r.status()});return r};
  const flag=async(name,value)=>checked('/q1c/flag',{name,value},[204]);
  let s;
  assert.notEqual((await get('/q1c/state')).status(),200,'guest state must deny');
  if(adapter==='moonshine') assert([302,401,403,404].includes((await get('/admin/moontrail/1/diff')).status()));
  if(adapter==='livewire') assert([302,401,403,404].includes((await get('/q1c/timeline/1')).status()));
  if(adapter==='headless') assert([401,403,404,419].includes((await post('/q1c/headless/preview',{modelVersion:1},false)).status()));
  controls.push({guestDenied:true});
  await login();
  s=await state();
  assert.equal(s.config_cached,phase==='cached');
  assert.equal(s.routes_cached,phase==='cached');
  assert(s.protected_unchanged && s.legacy_preserved && s.new_raw_clean);
  checkpoint='authorized-history-and-rollback';
  if(adapter==='moonshine'){
   const base='/admin/moontrail',preview=base+'/rollback/preview',confirm=base+'/rollback',target={modelVersion:s.version_id};
   const index=async()=>{const r=await page.goto(s.index);assert.equal(r.status(),200);await page.locator('.ms-al-kpi-card--total').waitFor()};
   const detail=async()=>{const r=await page.goto(s.detail);assert.equal(r.status(),200);await page.locator('.ms-activity-log-timeline').waitFor()};
   await index();
   const recheck=await checked('/q1c/render-recheck',{},[200]);
   const recheckData=await recheck.json();assert.equal(recheckData.revoked,true);controls.push({sameInstanceRevocation:true,cacheFlushAvailable:recheckData.cache_flush_available});
   assert.equal(await page.locator('.ms-al-kpi-card--total .ms-al-kpi-value').innerText(),phase==='active'?'3':'4');
   assert.equal(await page.locator('.ms-al-kpi-card--total').evaluate(e=>getComputedStyle(e).display),'flex');
   await checkPrivate();
   if(phase==='active'){
    await page.locator('.ms-al-kpi-card--created').click();
    await page.waitForLoadState('networkidle');
    assert(new URL(page.url()).searchParams.get('event')==='created');assert.equal(await page.locator('tbody tr:visible').filter({hasText:'ConsumerSubject'}).count(),1,'actual created filter row count');assert((await page.locator('tbody tr:visible').filter({hasText:'ConsumerSubject'}).innerText()).includes('Created'));controls.push({createdFilterRows:1});
    await index();
    const search=page.locator('.ms-al-inline-filters input[name=search]');
    await search.fill('created');await search.press('Enter');await page.waitForLoadState('networkidle');
    assert.equal(await page.locator('tbody tr:visible').filter({hasText:'ConsumerSubject'}).count(),1,'positive scoped search');assert((await page.locator('tbody tr:visible').filter({hasText:'ConsumerSubject'}).innerText()).includes('Created'));controls.push({positiveSearchRows:1});
    await index();
    await search.fill('LEGACY_DESC_PRIVATE');await search.press('Enter');await page.waitForLoadState('networkidle');
    assert.equal(await page.locator('tbody tr:visible').filter({hasText:'ConsumerSubject'}).count(),0,'raw legacy description matched search');
    await index();
    const r=await page.goto(s.legacy_detail);assert.equal(r.status(),200);await checkPrivate();
    const legacyDiff=await get(base+'/'+s.legacy_id+'/diff');assert.equal(legacyDiff.status(),200);
    assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await legacyDiff.text()));
   }
   await detail();
   await checkPrivate();
   if(phase==='active'){
    const v1=page.locator('.ms-al-tl-item').filter({has:page.locator('[aria-label="Version #1"]')});
    const diffResponse=page.waitForResponse(r=>r.url().includes('/versions/'+s.version_id+'/diff'));
    await v1.locator('.ms-al-btn-diff').click();
    assert.equal((await diffResponse).status(),200);
    await checkPrivate();
    const issue=async()=>{const r=await checked(preview,target,[200]);const d=await r.json();assert(d.confirmation);return d.confirmation};
    await checked(preview,target,[419],false);
    await checked(preview,{modelVersion:999999},[404]);
    await checked(preview,{modelVersion:s.wrong_version_id},[404]);
    for(const name of ['no_policy','deny_admin','isolated']){
      await flag(name,true); await checked(preview,target,[404]);
      if(adapter==='moonshine'){
       const res=await page.goto(s.detail);
       if(name==='isolated'){assert.equal(res.status(),200);await page.getByText('Version history and rollback are unavailable while isolated logs are configured.',{exact:true}).waitFor();assert.equal(await page.locator('.ms-al-btn-rollback').count(),0)}
       else assert([403,404].includes(res.status()));
      }
      await flag(name,false);
    }
    let revokedToken=await issue();
    await flag('deny_admin',true);
    await checked(confirm,{...target,confirmation:revokedToken},[404]);
    await flag('deny_admin',false);
    assert.equal((await state()).version,3);
    await flag('missing_rules',true);
    let token=await issue();
    await checked(confirm,{...target,confirmation:token},[422]);
    await flag('missing_rules',false);
    token=await issue();
    await checked(confirm,{modelVersion:s.wrong_version_id,confirmation:token},[404]);
    await checked('/q1c/mutate',{},[204]);
    await checked(confirm,{...target,confirmation:token},[409]);
    assert.equal((await state()).version,4);
    await detail();
    const [previewResponse]=await Promise.all([page.waitForResponse(r=>r.url().endsWith('/rollback/preview')),page.locator('.ms-al-tl-item').filter({has:page.locator('[aria-label="Version #1"]')}).locator('.ms-al-btn-rollback').click()]);
    assert.equal(previewResponse.status(),200);
    const dialog=page.locator('.ms-al-modal-dialog'); await dialog.waitFor();
    await dialog.locator('button[type=submit]:enabled').waitFor();
    token=await dialog.locator('input[name=confirmation]').inputValue();assert(token);
    const [confirmResponse]=await Promise.all([page.waitForResponse(r=>r.url().endsWith('/rollback')&&r.request().method()==='POST'),dialog.locator('button[type=submit]').click()]);assert.equal(confirmResponse.status(),302);
    await page.waitForLoadState('networkidle');
    await checked(confirm,{...target,confirmation:token},[409]);
   }
   await page.setViewportSize({width:430,height:820});
   await detail();await checkPrivate();
   if(phase==='cached'){
    const current=page.locator('.ms-al-tl-item').filter({has:page.locator('[aria-label="Version #5"]')});
    await current.waitFor();await current.getByText('Version #5',{exact:true}).waitFor();assert.equal(await current.locator('.ms-al-btn-rollback').count(),0);assert.equal(await current.locator('.ms-al-btn-diff').count(),0);
    const [diff]=await Promise.all([page.waitForResponse(r=>r.url().includes('/versions/'+s.version_id+'/diff')),page.locator('.ms-al-tl-item').filter({has:page.locator('[aria-label="Version #1"]')}).locator('.ms-al-btn-diff').click()]);
    assert.equal(diff.status(),200);
   }
   if(phase==='cached') await page.screenshot({path:join(evidence,'synthetic-narrow.png'),animations:'disabled'});
   assert(assets.has('/vendor/moontrail/moontrail.css'),'actual MoonTrail stylesheet not loaded');
  } else if(adapter==='livewire'){
   const rows=page.locator('[wire\\:key^="act-row-"]');
   const index=async()=>{const r=await page.goto(origin+'/q1c/ui');assert.equal(r.status(),200);await rows.first().waitFor()};
   const wire=(value)=>page.locator('[wire\\:click="'+value+'"]');
   const waitWire=async(action)=>{const [r]=await Promise.all([page.waitForResponse(r=>r.url().includes('/livewire/update')),action()]);assert.equal(r.status(),200);await page.waitForLoadState('networkidle');return r};
   await index();
   assert.equal(await rows.count(),phase==='active'?3:4);
   await checkPrivate();
   if(phase==='active'){
    const row=page.locator('[wire\\:key="act-row-'+s.legacy_id+'"]');
    await waitWire(()=>page.locator('[wire\\:model\\.live="event"]').selectOption('created'));
    assert.equal(await rows.count(),1);
    await index();
    await waitWire(()=>page.locator('input[wire\\:model\\.live\\.debounce\\.350ms="search"]').fill('created'));
    assert.equal(await rows.count(),1,'positive scoped search');assert((await rows.first().innerText()).includes('Created'));controls.push({positiveSearchRows:1});
    await index();
    await waitWire(()=>page.locator('input[wire\\:model\\.live\\.debounce\\.350ms="search"]').fill('LEGACY_DESC_PRIVATE'));
    assert.equal(await rows.count(),0);
    await index();
    await waitWire(()=>row.locator('[wire\\:click^="openDiff"]').click());
    await page.getByText('LegacySafeOld',{exact:true}).waitFor();await checkPrivate();
    await waitWire(()=>wire('close').filter({visible:true}).first().click());
    await waitWire(()=>row.locator('[wire\\:click^="openDetail"]').click());await checkPrivate();
    await waitWire(()=>wire('close').filter({visible:true}).first().click());
    const open=async()=>{await waitWire(()=>row.locator('[wire\\:click^="openTimeline"]').click());await wire('selectVersion('+s.version_id+')').waitFor()};
    for(const id of [2,999999]){
     const r=await page.goto(origin+'/q1c/timeline/'+id);assert([403,404].includes(r.status()),'direct denied/unknown timeline');
    }
    for(const name of ['no_policy','deny_admin','isolated']){
      await flag(name,true);
      const r=await page.goto(origin+'/q1c/timeline/1');
      if(name==='isolated'){assert.equal(r.status(),200);await page.getByText('Version history and rollback are unavailable while isolated logs are configured.',{exact:true}).waitFor();assert.equal(await page.locator('[wire\\:key^="version-"]').count(),0)}
      else assert([403,404].includes(r.status()),'direct denied/revoked timeline');
      await flag(name,false);
    }
    await index();await open();
    await waitWire(()=>wire('selectVersion('+s.version_id+')').click());
    await flag('missing_rules',true);
    await waitWire(()=>wire('promptRollback').click());await waitWire(()=>wire('rollback').click());
    await page.getByText('Rollback Error',{exact:true}).waitFor();
    assert.equal((await state()).version,3);
    await flag('missing_rules',false);
    await index();await open();
    await waitWire(()=>wire('selectVersion('+s.version_id+')').click());
    await waitWire(()=>wire('promptRollback').click());
    await flag('deny_admin',true);
    const [revoked]=await Promise.all([page.waitForResponse(r=>r.url().includes('/livewire/update')),wire('rollback').click()]);
    assert([403,404].includes(revoked.status()),'revoked livewire confirmation must deny');
    await flag('deny_admin',false);
    assert.equal((await state()).version,3);
    await index();await open();
    const wrongTarget=await Promise.all([page.waitForResponse(r=>r.url().includes('/livewire/update')),wire('selectVersion('+s.version_id+')').evaluate((button,id)=>{const component=window.Livewire.find(button.closest('[wire\\:id]').getAttribute('wire:id'));component.call('selectVersion',id).catch(()=>{})},s.wrong_version_id)]);
    assert([403,404].includes(wrongTarget[0].status()),'wrong subject version selection must deny');
    await index();await open();
    await waitWire(()=>wire('selectVersion('+s.version_id+')').click());
    await page.getByText('Original-Visible',{exact:true}).waitFor();await checkPrivate();
    await waitWire(()=>wire('promptRollback').click());
    await wire('rollback').waitFor();
    await checked('/q1c/mutate',{},[204]);
    await waitWire(()=>wire('rollback').click());
    await page.getByText('Rollback Error',{exact:true}).waitFor();
    assert.equal((await state()).version,4);
    await waitWire(()=>wire('promptRollback').click());
    let csrfProbeError;
    await page.route(origin+'/livewire/update',async route=>{
     try{
      const noCsrf=route.request().postDataJSON();delete noCsrf._token;
      const denied=await page.request.post(route.request().url(),{data:noCsrf,headers:{Accept:'application/json','X-Livewire':'true'},maxRedirects:0});
      assert.equal(denied.status(),419,'actual unconsumed confirmation without CSRF must deny');
      assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await denied.text()));
      const before=await state();assert.equal(before.version,4);assert.equal(before.consumed_count,0);
      controls.push({unconsumedLivewireCsrfDenied:true,versionBefore:before.version,consumedBefore:before.consumed_count});
     }catch(error){csrfProbeError=error}finally{await route.continue()}
    },{times:1});
    const response=await waitWire(()=>wire('rollback').click());
    if(csrfProbeError)throw csrfProbeError;
    assert(controls.some(c=>c.unconsumedLivewireCsrfDenied),'actual CSRF probe did not run');
    const replay=await page.request.post(response.url(),{data:response.request().postDataJSON(),headers:{Accept:'application/json','X-Livewire':'true'},maxRedirects:0});
    assert([200,403,404,409,419,422].includes(replay.status()));assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await replay.text()));
   }
   await page.setViewportSize({width:430,height:820});await index();await checkPrivate();
   if(phase==='cached'){
    await waitWire(()=>page.locator('[wire\\:key="act-row-'+s.legacy_id+'"]').locator('[wire\\:click^="openTimeline"]').click());
    await page.locator('[wire\\:key^="version-"]').first().waitFor();
    assert.equal(await page.locator('[wire\\:key^="version-"]').count(),5);
    await waitWire(()=>wire('selectVersion('+s.version_id+')').click());
    await checkPrivate();
   }
   if(phase==='cached') await page.screenshot({path:join(evidence,'synthetic-narrow.png'),animations:'disabled'});assert(assets.has('/q1c.css'),'host Tailwind stylesheet not loaded');
  } else {
   assert.equal(s.headless,true);
   assert.equal((await get('/admin/moontrail/versions/'+s.version_id+'/diff')).status(),404);
   assert.equal((await get('/livewire/livewire.js')).status(),404);
   if(phase==='active') {
    const preview='/q1c/headless/preview',confirm='/q1c/headless/confirm',target={modelVersion:s.version_id};
    const issue=async()=>{const r=await checked(preview,target,[200]);const d=await r.json();assert(d.confirmation);return d.confirmation};
    await checked(preview,target,[419],false);
    await checked(preview,{...target,omit_context:true},[404]);
    await checked(preview,{modelVersion:999999},[404]);
    await checked(preview,{modelVersion:s.wrong_version_id},[404]);
    for(const name of ['no_policy','deny_admin','isolated']){
      await flag(name,true); await checked(preview,target,[404]);
      if(adapter==='moonshine'){
       const res=await page.goto(s.detail);
       if(name==='isolated'){assert.equal(res.status(),200);await page.getByText('Version history and rollback are unavailable while isolated logs are configured.',{exact:true}).waitFor();assert.equal(await page.locator('.ms-al-btn-rollback').count(),0)}
       else assert([403,404].includes(res.status()));
      }
      await flag(name,false);
    }
    let revokedToken=await issue();
    await flag('deny_admin',true);
    await checked(confirm,{...target,confirmation:revokedToken},[404]);
    await flag('deny_admin',false);
    assert.equal((await state()).version,3);
    await flag('missing_rules',true);
    let token=await issue();
    await checked(confirm,{...target,confirmation:token},[422]);
    await flag('missing_rules',false);
    token=await issue();
    await checked(confirm,{modelVersion:s.wrong_version_id,confirmation:token},[404]);
    await checked('/q1c/mutate',{},[204]);
    await checked(confirm,{...target,confirmation:token},[409]);
    assert.equal((await state()).version,4);
    token=await issue();
    await checked(confirm,{...target,confirmation:token},[204]);
    await checked(confirm,{...target,confirmation:token},[409]);
   }
  }
  const final=await state();
  assert.equal(final.version,5);
  assert.equal(final.name,'Original-Visible');
  assert.equal(final.rollback,true);
  assert.equal(final.rollback_to,1);
  assert.equal(final.version_count,5);assert.equal(final.activity_count,4);assert.equal(final.consumed_count,1);
  assert(final.protected_unchanged && final.legacy_preserved && final.new_raw_clean);
  assert(final.verified_link,'verified original and preceding activity, explicit rollback version-only provenance');
  checkpoint='denied-actor';
  const deniedContext=await browser.newContext({viewport:{width:430,height:820}});
  try{
   await deniedContext.route('**/*',route=>route.request().url().startsWith(origin+'/')?route.continue():route.abort());
   const deniedPage=await deniedContext.newPage();observe(deniedPage);
   await deniedPage.goto(origin+(adapter==='moonshine'?'/admin/login':'/q1c/login'));
   await deniedPage.locator(adapter==='moonshine'?'input[name=username]':'input[name=email]').fill('denied@example.test');
   await deniedPage.locator('input[name=password]').fill('synthetic-only-password');
   await deniedPage.locator('form').first().locator('[type=submit]').first().click();await deniedPage.waitForLoadState('networkidle');
   const deniedState=await deniedPage.request.get(origin+'/q1c/state',{headers:{Accept:'application/json'},maxRedirects:0});
   assert.equal(deniedState.status(),403,'second authenticated actor must deny');assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await deniedState.text()));
   if(adapter==='moonshine'){
    const r=await deniedPage.request.get(origin+'/admin/moontrail/'+s.activity_id+'/diff',{headers:{Accept:'application/json'},maxRedirects:0});
    assert.equal(r.status(),404);assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await r.text()));
   }else if(adapter==='livewire'){
    const r=await deniedPage.goto(origin+'/q1c/timeline/1');assert([403,404].includes(r.status()));assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await r.text()));
   }else{
    await deniedPage.goto(origin+'/q1c/ui');
    const csrf=await deniedPage.locator('meta[name=csrf-token]').getAttribute('content');
    const r=await deniedPage.request.post(origin+'/q1c/headless/preview',{data:{modelVersion:s.version_id},headers:{Accept:'application/json','X-CSRF-TOKEN':csrf},maxRedirects:0});assert.equal(r.status(),404);assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await r.text()));
   }
   assert(!/Q1C_(?:PRIVATE_|DENIED_|LEGACY_)/.test(await deniedPage.content()));
   await Promise.allSettled(pending);controls.push({secondAuthenticatedActorDenied:true});
  }finally{await deniedContext.close()}
  checkpoint='final-verification';
  await Promise.allSettled(pending); assert.equal(networkLeaks.length,0,'sentinel in browser response');
  assert.equal(errors.length,0,'page errors');
  assert.equal(consoleLeaks.length,0,'sentinel in browser console');assert.equal(consoleExceptions.length,0,'browser console exceptions');
  // Record only synthetic aggregate checks, never auth/session/CSRF or snapshots.
  fs.writeFileSync(join(evidence,phase+'.json'),JSON.stringify({phase,adapter,initialVersion:s.version,finalVersion:final.version,rollbackTo:final.rollback_to,verifiedLink:final.verified_link,privateUnchanged:final.protected_unchanged,legacyPreserved:final.legacy_preserved,newRawClean:final.new_raw_clean,pageErrors:errors.length,assets:[...assets],wireLeakCount:networkLeaks.length,consoleLeakCount:consoleLeaks.length,consoleExceptions:consoleExceptions.length,activityCount:final.activity_count,versionCount:final.version_count,consumedCount:final.consumed_count,controls}));
 } finally {await browser.close()}
})().catch(err=>{
 const kind=['Error','AssertionError','TimeoutError','TypeError','ReferenceError','SyntaxError'].includes(err?.name)?err.name:'Unknown';
 const code=typeof err?.code==='string'&&/^[A-Z_]{1,40}$/.test(err.code)?err.code:null;
 const diagnostic={phase,checkpoint,kind,code,message_sha256:createHash('sha256').update(String(err?.message??'')).digest('hex')};
 fs.writeFileSync(join(evidence,'browser-failure.json'),JSON.stringify(diagnostic));
 console.error('Browser fixture failure',JSON.stringify(diagnostic));process.exitCode=1;
});
