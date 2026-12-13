// Audit46 kredensial: simulasi UI tersentuh Fonnte (promo) + tetangga
// (modal/FAQ di blok script lain, closePromoBanner satu blok promo).
// Render file:// Chromium lokal, harness DOM minimal. Halaman asli
// butuh sesi member; login uji tidak tersedia -> terautentikasi NOT RUN.
import fs from 'node:fs';
import { execFileSync } from 'node:child_process';
import { chromium } from 'playwright';
let pass=0, fail=0;
const ck=(l,c)=>{ if(c){pass++;console.log('PASS '+l);}else{fail++;console.log('FAIL '+l);} };
const files=['index_promonotif.php','index_trafik.php'];
const browser=await chromium.launch();
for(const f of files){
  const src=fs.readFileSync('/home/hatch/workspace/pl28d-work/mvp-p1/audit45-staging/source/member/'+f,'utf8');
  ck(f+' tanpa fonnte/token=', !/fonnte|token=[A-Za-z0-9]/.test(src));
  const blocks=[...src.matchAll(/<script([^>]*)>([\s\S]*?)<\/script>/g)]
    .filter(m=>!m[1].includes('src=') && m[2].trim().length>0).map(m=>m[2]);
  ck(f+' blok script inline ditemukan ('+blocks.length+')', blocks.length>=2);
  let syntaxOk=true;
  blocks.forEach((js,i)=>{
    fs.writeFileSync('/tmp/a46k-'+f+'-'+i+'.js', js);
    try{ execFileSync('node',['--check','/tmp/a46k-'+f+'-'+i+'.js']); }
    catch(e){ syntaxOk=false; console.log('  node --check gagal blok '+i); }
  });
  ck(f+' node --check semua blok inline', syntaxOk);
  // Render: blok modal/FAQ + blok promo (blok chart ApexCharts trafik
  // butuh CDN, hanya dicek sintaks; render-nya NOT RUN di file://)
  const renderBlocks=blocks.filter(b=>b.includes('promos')||b.includes('openModal'));
  const dom='<!doctype html><html><body>'
    +'<div id="promoBanner"><p id="promoText"></p></div>'
    +'<div id="modal" class="hidden"></div>'
    +'<input type="checkbox" id="faq1"><div id="faq1_content" class="hidden">isi</div>'
    + renderBlocks.map(js=>'<script>'+js+'</'+'script>').join('')
    +'</body></html>';
  fs.writeFileSync('/tmp/a46k-'+f+'.html', dom);
  const page=await browser.newPage();
  const errors=[]; const reqs=[];
  page.on('pageerror',e=>errors.push(String(e)));
  page.on('request',r=>{ if(!r.url().startsWith('file://')) reqs.push(r.url()); });
  await page.goto('file:///tmp/a46k-'+f+'.html');
  await page.waitForTimeout(300);
  const href=await page.locator('#promoText a.promo-link').getAttribute('href').catch(()=>null);
  const text=await page.locator('#promoText').innerText();
  ck(f+' promo render teks', text.includes('potongan 50%'));
  ck(f+' href promo lokal #', href==='#');
  await page.locator('#promoText a.promo-link').click();
  await page.waitForTimeout(150);
  ck(f+' klik promo tidak keluar halaman', page.url().startsWith('file:///tmp/a46k-'));
  // tetangga satu blok: closePromoBanner
  await page.evaluate(()=>closePromoBanner());
  const bannerDisplay=await page.locator('#promoBanner').evaluate(e=>e.style.display);
  ck(f+' tetangga closePromoBanner jalan', bannerDisplay==='none');
  // tetangga blok lain: openModal/closeModal + FAQ toggle
  await page.evaluate(()=>openModal());
  ck(f+' tetangga openModal jalan', await page.locator('#modal').evaluate(e=>!e.classList.contains('hidden')));
  await page.evaluate(()=>closeModal());
  ck(f+' tetangga closeModal jalan', await page.locator('#modal').evaluate(e=>e.classList.contains('hidden')));
  await page.locator('#faq1').click();
  ck(f+' tetangga FAQ toggle jalan', await page.locator('#faq1_content').evaluate(e=>!e.classList.contains('hidden')));
  ck(f+' nol request eksternal', reqs.length===0);
  ck(f+' nol pageerror', errors.length===0);
  if(errors.length) console.log('  pageerror:',errors);
  await page.close();
}
await browser.close();
console.log(`UI-SIM-A46K PASS=${pass} FAIL=${fail}`);
process.exit(fail?1:0);
