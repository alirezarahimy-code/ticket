const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const html = fs.readFileSync('food-ticket-web/index.html','utf8');
const order = fs.readFileSync('assets/food-order.js','utf8');
const extract = (src, a, b) => src.slice(src.indexOf(a),src.indexOf(b,src.indexOf(a)));

test('mixed status leaves report totals unchanged', () => {
  const rows = [{identity:'a',amountValue:5500000,excused:true,iso:'2026-11-01'}, {identity:'a',amountValue:5500000,excused:false,iso:'2026-11-02'}];
  const s={sorted:x=>x,filtered:()=>rows,fa:x=>String(x),rial:x=>String(x)};
  vm.runInNewContext(extract(html,'function rowsForMode(mode)','function groupStats()')+'; result=rowsForMode("list")',s);
  assert.equal(s.result[0].amountValue,11000000);
  assert.equal(s.result[0].count,2);
  assert.equal(s.result[0].short,'1 موجه، 1 غیرموجه');
});

test('proxy warning is shown for the verified recipient after calendar readiness', async () => {
  const messages=[], bodies=[];
  const dialog={setAttribute(){},addEventListener(){},showModal(){messages.push(this.innerHTML);}};
  const context={esc:String,document:{getElementById:()=>null,createElement:()=>dialog,body:{appendChild(){}}},state:{targetMode:'proxy',targetId:12,targetName:'گیرنده',nationalCode:'1234567890',flowRequestId:5,recipientReady:true},selfName:'کاربر جاری',window:{alert:x=>messages.push(x)},
    request:async (_route,_query,opts)=>{bodies.push(JSON.parse(opts.body));return {warning:{count:2,amount:11000000,estimated:true,missing:0}};}};
  vm.runInNewContext(extract(order,'async function showAbsenceWarning','  function activateRecipient()'),context);
  let ready;
  const job=context.showAbsenceWarning(5,new Promise(resolve=>{ready=resolve;}));
  assert.equal(messages.length,0);
  ready();await job;
  assert.deepEqual(bodies,[{employee_id:12,national_code:'1234567890'}]);
  assert.match(messages[0],/گیرنده.*داشته اید.*حدوداً/);
  assert.match(messages[0],/سامانه آریا.*پیام مدیر سامانه/);
  assert.equal((messages[0].match(/<strong class="fo-absence-value">/g)||[]).length,3);
  await context.showAbsenceWarning(4,Promise.resolve());
  assert.equal(messages.length,1);
});
