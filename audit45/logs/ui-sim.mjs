// Simulasi UI audit45: blok <script> inline promo dari kedua berkas
// member terpatch, node --check + render file:// Chromium lokal.
// Halaman aslinya butuh sesi member; harness DOM minimal memakai
// elemen #promoText yang sama seperti halaman.
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';
let pass=0, fail=0;
const ck=(l,c)=>{ if(c){pass++;console.log('PASS '+l);}else{fail++;console.log('FAIL '+l);} };
const files=['index_promonotif.php','index_trafik.php'];
const browser=await chromium.launch();
for(const f of files){
  const src=fs.readFileSync('/home/hatch/workspace/pl28d-work/mvp-p1/audit45-staging/source/member/'+f,'utf8');
  ck(f+' tanpa fonnte/token', !/fonnte|token=/i.test(src));
  const blocks=[...src.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(m=>m[1]).filter(b=>b.includes('promos'));
  ck(f+' blok script promo ditemukan', blocks.length===1);
  const js=blocks[0];
  fs.writeFileSync('/tmp/a45-'+f+'.js', js);
  try{ execFileSync('node',['--check','/tmp/a45-'+f+'.js']); ck(f+' node --check', true);}catch(e){ ck(f+' node --check', false); }
  const html='<!doctype html><html><body><p id="promoText"></p><script>'+js+'</'+'script></body></html>';
  fs.writeFileSync('/tmp/a45-'+f+'.html', html);
  const page=await browser.newPage();
  const errors=[]; const reqs=[];
  page.on('pageerror',e=>errors.push(String(e)));
  page.on('request',r=>{ if(!r.url().startsWith('file://')) reqs.push(r.url()); });
  await page.goto('file:///tmp/a45-'+f+'.html');
  await page.waitForTimeout(300);
  const href=await page.locator('#promoText a.promo-link').getAttribute('href').catch(()=>null);
  const text=await page.locator('#promoText').innerText();
  ck(f+' promo render teks', text.includes('potongan 50%'));
  ck(f+' href promo lokal # (bukan eksternal)', href==='#');
  await page.locator('#promoText a.promo-link').click();
  await page.waitForTimeout(200);
  ck(f+' klik promo tidak keluar halaman', page.url().startsWith('file:///tmp/a45-'));
  ck(f+' nol request eksternal', reqs.length===0);
  ck(f+' nol pageerror', errors.length===0);
  if(errors.length) console.log('  pageerror:',errors);
  await page.close();
}
await browser.close();
console.log(`UI-SIM PASS=${pass} FAIL=${fail}`);
process.exit(fail?1:0);
