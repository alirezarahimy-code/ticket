const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname,'../..');
const read = f => fs.readFileSync(path.join(root,f),'utf8');
const js = read('assets/food-order.js');
function block(from,to) { return js.slice(js.indexOf(from),js.indexOf(to,js.indexOf(from))); }

test('calendar ribbons use distinct colors and never mark a future/adjacent/dinner cell', () => {
  const s = {};
  vm.runInNewContext(block('function absenceBadge','  function renderCalendar'),s);
  const data = {today:'2026-12-03',absence_marks:{'2026-12-01':'absent','2026-12-02':'excused','2026-12-03':'pending','2026-12-04':'absent'}};
  const mark = (day, current=true, meal='lunch') => s.absenceBadge({iso:'2026-12-0'+day,isCurrentMonth:current},data,meal);
  assert.equal(mark(1).color,'is-absent');
  assert.equal(mark(2).color,'is-excused');
  assert.equal(mark(2).label,'غیبت موجه');
  assert.equal(mark(3).label,'هنوز فیش ثبت نشده');
  assert.equal(mark(4),null);
  assert.match(read('assets/food-order.css'),/fo-absence-ribbon\.is-excused \{ background:#bae6fd; color:#0c4a6e/);
  assert.equal(mark(1,false),null);
  assert.equal(mark(1,true,'dinner'),null);
  assert.match(js,/fo-day-number-row.*fo-absence-ribbon/);
  assert.match(read('assets/food-order.css'),/fo-absence-ribbon \{[^}]*margin-block-start/);
  assert.match(js,/fo-day-number-row.*faDigits\(cell.day\) \+ '<\/span>' \+ markHtml/);
  assert.match(read('assets/food-order.css'),/fo-absence-ribbon-label \{[^}]*font-size:14px[^}]*white-space:nowrap/);
});

test('an older proxy calendar response cannot overwrite a newer recipient', async () => {
  const pending=[];
  const s={state:{flowRequestId:1,targetMode:'proxy',targetId:12,nationalCode:'1234567890',mealType:'lunch'},render(){},monthKey:()=> '1405-09',normalizedDigits:String,request:()=>new Promise(resolve=>pending.push(resolve))};
  vm.runInNewContext(block('var monthRequestId','  // فهرست سفارش‌ها'),s);
  const older=s.loadMonth();
  s.state.flowRequestId++;s.state.targetMode='self';
  const newer=s.loadMonth();
  pending[1]({absence_marks:{self:'absent'}});await newer;
  pending[0]({absence_marks:{other:'absent'}});await older;
  assert.deepEqual(s.state.monthData.absence_marks,{self:'absent'});
});

test('warning template substitutes tokens and treats markup as text', async () => {
  const dialog={setAttribute(){},addEventListener(){},showModal(){}};
  const s={selfName:'<کاربر>',state:{targetMode:'self',flowRequestId:1,recipientReady:true},request:async()=>({warning:{count:2,missing:1,amount:5500000,estimated:true},template:'<b>{ نام }</b> {تعداد} {بازه} {مبلغ}'}),esc:x=>String(x).replaceAll('<','&lt;').replaceAll('>','&gt;'),document:{getElementById:()=>null,createElement:()=>dialog,body:{appendChild(){}}}};
  vm.runInNewContext(block('async function showAbsenceWarning','  function activateRecipient'),s);
  await s.showAbsenceWarning(1,Promise.resolve());
  assert.match(dialog.innerHTML,/&lt;b&gt;<strong class="fo-absence-value">&lt;کاربر&gt;<\/strong>&lt;\/b&gt; <strong class="fo-absence-value">۲<\/strong> ماه جاری/);
  assert.match(dialog.innerHTML,/حدوداً .*ریال.*نرخ ۱ وعده مشخص نیست/);
  assert.doesNotMatch(dialog.innerHTML,/<b>/);
  assert.equal((dialog.innerHTML.match(/class="fo-absence-value"/g)||[]).length,3);
  assert.match(read('assets/food-order.css'), /fo-absence-value\{color:#ad2020;font-family:"B Titr"/);
});

test('personal calendar routes require the ordering grant and verify the proxy before using the selected recipient', () => {
  const php = read('food-order.php');
  const self = php.slice(php.indexOf("$route === 'month'"),php.indexOf("$route === 'proxy-month'"));
  const proxy = php.slice(php.indexOf("$route === 'proxy-month'"),php.indexOf("$route === 'guest-requests'"));
  assert.match(self,/food_order_require_permission\(\$user, 'foodorder.self'\)[\s\S]*food_order_personal_month\(\$month, \$user,/);
  assert.match(proxy,/food_order_require_permission\(\$user, 'foodorder.self'\)[\s\S]*food_order_verify_employee_national_code\([\s\S]*food_order_personal_month\([^\n]*\$target,/);
});

test('settings buttons insert all four exact tokens at the selection without submitting', () => {
  const html = read('index.php'), script = read('assets/food-warning-template.js');
  assert.match(html, /type="button" class="button secondary" data-food-warning-token/);
  assert.match(html, /نام.*تعداد.*بازه.*مبلغ/);
  let callback, focused = 0;
  const field = {value:'متن X پایان',selectionStart:4,selectionEnd:5,maxLength:1200,focus(){focused++;},dispatchEvent(){},
    setRangeText(value,start,end){this.value=this.value.slice(0,start)+value+this.value.slice(end);this.selectionStart=this.selectionEnd=start+value.length;}};
  const card = {contains:()=>true,addEventListener:(event, fn)=>{assert.equal(event,'click');callback=fn;}};
  vm.runInNewContext(script,{document:{getElementById:id=>id==='food-warning-template'?field:card},Event:function(){}});
  for (const token of ['نام','تعداد','بازه','مبلغ']) callback({target:{closest:()=>({dataset:{foodWarningToken:token}})}});
  assert.equal(field.value,'متن {نام}{تعداد}{بازه}{مبلغ} پایان');
  assert.equal(focused,4);
});
