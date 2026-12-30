const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const {test} = require('node:test');
const source = fs.readFileSync('assets/food-menu.js', 'utf8');

function fixture(responses, grants = {}) {
  const calls = [];
  const context = vm.createContext({
    FOOD_TICKET_CAN_MENU_EDIT: true,
    FOOD_TICKET_CAN_INVOICE_EDIT: true, FOOD_TICKET_CAN_INVOICE_DELETE: true,
    ...grants,
    FOOD_TICKET_VIEWS: {reports: true},
    FoodOrderCalendar: {jalaliDateFromIso: () => [1405, 7, 1]},
    FormData: class extends Map { constructor(form) { super(form && Object.entries(form.fields)); } },
    confirm: () => true, URLSearchParams, document: {activeElement:null, dispatchEvent(){}}, Event: class {},
    fetch: async (url, opts) => {
      calls.push({url, opts});
      const next = responses.shift();
      assert.ok(next, 'unexpected request');
      return {ok: !next.error, text: async () => JSON.stringify(next)};
    },
  });
  vm.runInContext(source.replace('  global.FoodMenuUI = {', `
    render = function() {};
    global.testHooks = { state, uploadReconciliationInvoice, renderInvoicePriceModal, eventSubmit, eventClick, invoicePriceDigits, formatInvoiceAmount, deleteReconciliationInvoice };
    global.FoodMenuUI = {`), context);
  const file = {name:'invoice.pdf'};
  const form = {fields:{invoice_month:'۱۴۰۵/۰۷',invoice_date:'2026-09-23',supplier_name:'Test',invoice_number:'A',portion_count:'12',amount_irr:'۵۵٬۰۰۰٬۰۰۰'},elements:{file:{files:[file]}}};
  return {...context.testHooks, calls, form, file};
}
const food = {food_id:8,food_name:'جوجه',price_irr:null,menu_dates:['1405/07/02','1405/07/15']};
test('loads selected month, retains grouped Persian prices and file after a rejected save', async () => {
  const f=fixture([{month:'1405/07', price_foods:[food]}, {error:'خطای آزمایشی'}, {message:'ثبت شد'}, {month:'1405/07'}]);
  await f.uploadReconciliationInvoice(f.form);
  assert.match(f.calls[0].url, /month=1405%2F07/);
  const backdrop = {dataset:{fmAction:'invoice-price-backdrop'},closest:(sel)=>sel==='[data-fm-action]' ? backdrop : null};
  f.eventClick({target:backdrop,preventDefault(){}});
  assert.ok(f.state.invoicePriceModal);
  assert.match(f.renderInvoicePriceModal(), /۰۷\/۰۲ - ۰۷\/۱۵/);
  assert.equal(f.invoicePriceDigits('12.25'), '');
  f.state.invoicePriceModal.values[8]='۵٬۵۰۰٬۰۰۰';
  await f.uploadReconciliationInvoice(null,[{food_id:8, price_irr:f.invoicePriceDigits('۵٬۵۰۰٬۰۰۰')}]);
  const payload = f.calls[1].opts.body;
  assert.deepEqual(JSON.parse(payload.get('prices_json')), [{food_id:8,price_irr:'5500000'}]);
  assert.equal(payload.get('amount_irr'),'55000000');
  assert.equal(payload.get('file'),f.file);
  assert.match(f.renderInvoicePriceModal(), /خطای آزمایشی/);
  assert.match(f.renderInvoicePriceModal(), /۵٬۵۰۰٬۰۰۰/);
  await f.uploadReconciliationInvoice(null,[{food_id:8, price_irr:'5500000'}]);
  assert.equal(f.state.invoicePriceModal,null);
  assert.equal(f.state.invoiceFile,null);
});

test('duplicate creation is blocked before opening prices, but edit keeps original attachment', async () => {
  const report={month:'1405/07',invoices:[{id:21}],price_foods:[food]};
  const f=fixture([report,report,{message:'ویرایش شد'},report]);
  await f.uploadReconciliationInvoice(f.form);
  assert.match(f.state.error, /ویرایش/);
  assert.equal(f.state.invoicePriceModal,null);
  assert.equal(f.calls.length,1);
  f.state.invoiceEditId=21;
  f.state.invoiceFile=null;
  f.form.elements.file.files=[];
  await f.uploadReconciliationInvoice(f.form);
  assert.ok(f.state.invoicePriceModal);
  await f.uploadReconciliationInvoice(null,[{food_id:8,price_irr:'5500000'}]);
  assert.equal(f.calls[2].opts.body.get('invoice_id'),'21');
  assert.equal(f.calls[2].opts.body.has('file'),false);
});

test('groups prices without losing digits and deletes by confirmed invoice ID', async () => {
  const f = fixture([{message:'حذف شد'}, {month:'1405/07'}]);
  assert.equal(f.formatInvoiceAmount('5500000'), '۵٬۵۰۰٬۰۰۰');
  assert.equal(f.formatInvoiceAmount('٥٥٠٠٠٠٠'), '۵٬۵۰۰٬۰۰۰');
  assert.equal(f.invoicePriceDigits(f.formatInvoiceAmount('999999999999999')), '999999999999999');
  await f.deleteReconciliationInvoice(21);
  assert.match(f.calls[0].url, /invoice-delete/);
  assert.equal(f.calls[0].opts.method, 'POST');
  assert.deepEqual(JSON.parse(f.calls[0].opts.body), {invoice_id:21});
});


test('menu edit does not grant invoice edit or invoice deletion', async () => {
  const f=fixture([], {FOOD_TICKET_CAN_INVOICE_EDIT:false,FOOD_TICKET_CAN_INVOICE_DELETE:false});
  f.state.invoiceEditId=21;
  await f.uploadReconciliationInvoice(f.form);
  await f.deleteReconciliationInvoice(21);
  assert.equal(f.calls.length,0);
});

test('invoice edit works without menu edit and does not grant deletion', async () => {
  const f=fixture([{month:'1405/07',price_foods:[food]}], {FOOD_TICKET_CAN_MENU_EDIT:false,FOOD_TICKET_CAN_INVOICE_DELETE:false});
  await f.uploadReconciliationInvoice(f.form);
  assert.equal(f.calls.length,0);
  f.state.invoiceEditId=21;
  await f.uploadReconciliationInvoice(f.form);
  assert.ok(f.state.invoicePriceModal);
  await f.deleteReconciliationInvoice(21);
  assert.equal(f.calls.length,1);
});
