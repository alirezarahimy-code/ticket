const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const html=fs.readFileSync('food-ticket-web/index.html','utf8');
const section=html.slice(html.indexOf('const excuseUserPicker='),html.indexOf('function aggDownloadUrl'));
function fixture(){
 const rows=[{dataset:{search:'علی رضایی 123'},hidden:false},{dataset:{search:'مریم احمدی 456'},hidden:false}];
 const count={},empty={},callbacks=[],calls=[];
 const ctx={document:{addEventListener(){},getElementById:id=>({'absence-excuse-load':{},'excuse-visible-count':count,'excuse-empty':empty}[id]),querySelectorAll:()=>rows},todayJalali:()=> '1405/10/01',esc:String,toFaDigits:String,render(){},queueMicrotask:f=>callbacks.push(f),api:async url=>{calls.push(url);return {items:[{id:1,name:'علی',pc:'123',is_excused:false}]};}};
 vm.createContext(ctx);vm.runInContext(section+';globalThis.editor=excuseEditor;',ctx);
 return {ctx,rows,count,empty,callbacks,calls};
}
test('first opening queues one load for the current Jalali day',async()=>{
 const f=fixture();f.ctx.absenceExcuseView();f.ctx.absenceExcuseView();assert.equal(f.callbacks.length,1);
 f.callbacks[0]();await new Promise(setImmediate);
 assert.deepEqual(f.calls,['/api/absence-excuses?date=1405%2F10%2F01']);assert.equal(f.ctx.editor.loaded,true);
 assert.match(f.ctx.absenceExcuseView(),/data-jalali/);
});
test('live search normalizes Persian and Arabic text without requests or deleting drafts',()=>{
 const f=fixture();f.ctx.editor.items=[{},{}];f.ctx.editor.draft.set(1,{id:1,is_excused:true});
 f.ctx.editor.query='علي ١۲';f.ctx.refreshExcuseSearch();
 assert.deepEqual(f.rows.map(r=>r.hidden),[false,true]);assert.equal(f.ctx.editor.draft.size,1);assert.equal(f.calls.length,0);
 f.ctx.editor.query='نام ناشناس';f.ctx.refreshExcuseSearch();assert.equal(f.empty.hidden,false);
});


test('username tab requests exact username and shows dates for separate absences',async()=>{
 const f=fixture();f.ctx.editor.mode='history';
 await f.ctx.loadExcuseHistory('team.user');
 assert.deepEqual(f.calls,['/api/absence-excuses?username=team.user']);
 f.ctx.editor.items=[{id:7,date:'2026-11-01',jalali_date:'1405/08/10',name:'علی',pc:'123',food:'ناهار'}, {id:7,date:'2026-11-02',jalali_date:'1405/08/11',name:'علی',pc:'123',food:'ناهار'}];
 f.ctx.editor.draft.set('2026-11-01',{id:7,is_excused:true});
 const markup=f.ctx.absenceExcuseView();
 assert.match(markup,/data-excuse-id="2026-11-01".*?checked/);
 assert.match(markup,/data-excuse-id="2026-11-02"/);
 assert.equal((markup.match(/checked/g)||[]).length,1);
 assert.doesNotMatch(markup,/id="excuse-search"|کد پرسنلی: /);
 assert.match(markup,/سوابق غیبت:/);
 assert.ok(markup.indexOf('ثبت تغییرات')<markup.indexOf('data-excuse-id'));
 f.ctx.editor.mode='day';
 assert.match(f.ctx.absenceExcuseView(),/id="excuse-search"/);
});

test('username picker queries on typing and ignores stale results',async()=>{
 const f=fixture(), pending=[], requests=[];
 f.ctx.setTimeout=fn=>{pending.push(fn);return pending.length;};f.ctx.clearTimeout=()=>{};
 f.ctx.api=async url=>{requests.push(url);return {items:[{username:'ali',name:'علی',pc:'123'}]};};
 f.ctx.findExcuseUsers('ع');f.ctx.findExcuseUsers('علی');
 await pending[1]();await pending[0]();
 const picker=vm.runInContext('excuseUserPicker',f.ctx);
 assert.equal(picker.query,'علی');assert.equal(picker.items[0].username,'ali');
 assert.match(requests[0],/absence-excuse-users\?q=%D8%B9%D9%84%DB%8C/);
 f.ctx.closeExcuseUsers();assert.equal(picker.open,false);
});
