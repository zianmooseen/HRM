import {test,expect,api,manifest,note,login,budget} from '../support/fixtures.js';
import {test as guest} from '@playwright/test';
import {execFileSync} from 'node:child_process';
import {randomUUID,createHash} from 'node:crypto';
import path from 'node:path';
const fixture=(mode:string,cookie:string)=>execFileSync('php',['qa/fixture.php',mode],{cwd:path.resolve('..'),env:process.env,input:JSON.stringify({cookie})}).toString();
const sessionCookie=async(context:any)=>(await context.cookies()).find((c:any)=>c.name.startsWith('ten001_')).value;

guest('SEC-008 @critical @security sign-in renews the decrypted session identity',async({page,context},info)=>{
 await note(info,['Create anonymous CSRF session','Hash decrypted fixture session ID without publishing it','Sign in normally as A.admin','Verify session ID hash changed']);
 await context.request.get('/sanctum/csrf-cookie');const before=fixture('session-fingerprint',await sessionCookie(context));
 await login(page,'A.admin');const after=fixture('session-fingerprint',await sessionCookie(context));expect(after).not.toBe(before);
});
guest('AUTH-006 @critical @security expired file session denies API and protected UI',async({page,context},info)=>{
 await note(info,['Sign in normally as A.admin','Drain dashboard requests and close the page before aging its isolated session file','GET /api/me must return 401','Open protected employee page in the same context; expect login']);
 await login(page,'A.admin');
 // Wait for in-flight requests to finish saving the session before aging the file.
 await page.waitForLoadState('networkidle');
 await page.close();
 fixture('expire-session',await sessionCookie(context));
 expect((await api(context,'anonymous','/me')).status()).toBe(401);
 const protectedPage=await context.newPage();
 await protectedPage.goto('/employees',{waitUntil:'domcontentloaded'});
 await expect(protectedPage).toHaveURL(/\/login/);
});
guest('AUTH-005 @security inactive synthetic account cannot sign in',async({context},info)=>{
 await note(info,['Use seeded inactive account','POST valid identifier/password with CSRF','Expect generic 422 and /me 401']);
 await context.request.get('/sanctum/csrf-cookie');await budget('login');
 const r=await api(context,'anonymous','/login','POST',manifest.disabled_accounts.A);expect(r.status()).toBe(422);
 expect((await api(context,'anonymous','/me')).status()).toBe(401);
});
guest('SEC-001 @security disabled public employee invitation acceptance returns 404',async({context},info)=>{
 await note(info,['Create an anonymous CSRF session','POST to public invitation acceptance with invitations disabled','Expect 404, no business payload, and no authenticated session']);
 await context.request.get('/sanctum/csrf-cookie');
 const response=await api(context,'anonymous','/employee-invitations/accept','POST',{});
 expect(response.status()).toBe(404);
 const body=await response.json();
 expect(body.success).toBe(false);
 expect(body.data).toBeUndefined();
 expect((await api(context,'anonymous','/me')).status()).toBe(401);
});
const publicApiRoutes = new Set(['api/login', 'api/employee-invitations/accept']);
for(const route of manifest.routes.filter((r:any)=>r.uri.startsWith('api/')&&!publicApiRoutes.has(r.uri)).flatMap((r:any)=>r.methods.filter((m:string)=>m!=='HEAD').map((method:string)=>({...r,methods:[method]})))) {
 const method=route.methods[0];const url='/'+route.uri.replace(/^api\//,'').replace(/\{[^}]+\}/g,'999999');
 guest(`SEC-001 @security anonymous ${method} ${url}`,async({context},info)=>{
  await note(info,['Create anonymous CSRF session',`${method} /api${url} with no authenticated user`,'Expect 401 and no protected business payload']);
  await context.request.get('/sanctum/csrf-cookie');const r=await api(context,'anonymous',url,method,method==='GET'?undefined:{});
  expect(r.status()).toBe(401);expect((await r.json()).success).toBe(false);
 });
}
test('ORG-008 @regression referenced branch cannot be silently deleted',async({context},info)=>{
 await note(info,['Create unique branch and an employee assigned to it','DELETE branch without reassignment','Expect 422/409 rather than silent dangling assignment']);
 const br=await api(context,'A.admin','/branches','POST',{name:'QA referenced',code:'QA-'+randomUUID().slice(0,8),status:'active'});expect(br.status()).toBe(201);const branch=(await br.json()).data.branch;
 const er=await api(context,'A.admin','/employees','POST',{employee_code:'QA-'+randomUUID().slice(0,10),first_name:'QA',last_name:'Branch',status:'draft',branch_id:branch.id});expect(er.status()).toBe(201);
 const del=await api(context,'A.admin','/branches/'+branch.id,'DELETE');expect([409,422]).toContain(del.status());
});
test('SEC-004 @security stored script-like employee name is rendered inertly',async({page,context},info)=>{
 await note(info,['Create draft with script-like display_name','Open its detail screen','Verify exact inert heading and no script execution']);
 const name='<img src=x onerror="window.__qa_xss=1">';const r=await api(context,'A.admin','/employees','POST',{employee_code:'QA-'+randomUUID().slice(0,10),first_name:'QA',last_name:'XSS',display_name:name,status:'draft'});expect(r.status()).toBe(201);const id=(await r.json()).data.employee.id;
 await page.goto('/employees/'+id,{waitUntil:'domcontentloaded'});await expect(page.locator('main h1')).toHaveText(name);expect(await page.evaluate(()=>(window as any).__qa_xss)).toBeUndefined();
});
for(const [id,name,bytes] of [
 ['DOC-004','spoof.pdf',Buffer.from('<?php echo "not a PDF";')],
 ['DOC-006','empty.pdf',Buffer.alloc(0)],
] as const) test(`${id} @security invalid document leaves no metadata`,async({context},info)=>{
 await note(info,[`Upload ${name} as a purported PDF`,'Expect 422','Verify employee document count unchanged']);
 const before=(await (await api(context,'A.admin','/documents?employee_id=8101')).json()).data.documents;
 await budget('A.admin');const token=(await context.cookies()).find(c=>c.name==='XSRF-TOKEN')!;
 const r=await context.request.post('/api/documents',{headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,'X-XSRF-TOKEN':decodeURIComponent(token.value)},multipart:{employee_id:'8101',document_type:'other',file:{name,mimeType:'application/pdf',buffer:bytes}}});expect(r.status()).toBe(422);
 const after=(await (await api(context,'A.admin','/documents?employee_id=8101')).json()).data.documents;expect(after).toEqual(before);
});
test('DOC-008 @regression private PDF bytes round trip through authorized download',async({context},info)=>{
 await note(info,['Upload harmless synthetic PDF','Download exact document ID through authenticated API','Compare SHA-256 bytes','Delete and verify download unavailable']);
 const bytes=Buffer.from('%PDF-1.4\n% SYNTHETIC QA\n%%EOF\n');await budget('A.admin');const token=(await context.cookies()).find(c=>c.name==='XSRF-TOKEN')!;
 const r=await context.request.post('/api/documents',{headers:{Accept:'application/json',Origin:process.env.QA_BASE_URL!,'X-XSRF-TOKEN':decodeURIComponent(token.value)},multipart:{employee_id:'8101',document_type:'other',file:{name:'qa.pdf',mimeType:'application/pdf',buffer:bytes}}});expect(r.status()).toBe(201);const doc=(await r.json()).data.document;
 try{const download=await api(context,'A.admin','/documents/'+doc.id+'/download');expect(download.status()).toBe(200);expect(createHash('sha256').update(await download.body()).digest('hex')).toBe(createHash('sha256').update(bytes).digest('hex'));}
 finally{expect((await api(context,'A.admin','/documents/'+doc.id,'DELETE')).status()).toBe(200);}
 expect((await api(context,'A.admin','/documents/'+doc.id+'/download')).status()).toBe(404);
});
