import test from 'node:test';
import assert from 'node:assert/strict';
import {runBusinessHandler} from '../lib/php-runtime.mjs';

const input=()=>({action:'order',hasReceiptTable:false,
  me:{companyId:'1',siteId:'2',sellerId:'VAN',sellerSubId:'SUB',sellerLogin:'seller'},
  account:{LINEID:'9',seller_code:'0123',SELLER_SUB_ID:'SUB'},
  body:{requestId:'MO261208'+'a'.repeat(20),mode:'book',customer:'STORE',sellerCode:'0123',
    createdAt:'2026-12-08T01:00:00.000Z',transactionDate:'2026-12-08',lines:[{sku:'SKU',unit:'IT',quantity:2,price:10}]},
});

class BusinessDatabase{
  constructor(existing=false,invoiceType='MOBILE'){this.existing=existing;this.invoiceType=invoiceType;this.messages=[];this.active=false;}
  async rollback(){this.active=false;}
  async message(raw){
    const message=JSON.parse(raw);this.messages.push(message);
    if(message.operation==='begin'){this.active=true;return JSON.stringify({ok:true});}
    if(['commit','rollback'].includes(message.operation)){this.active=false;return JSON.stringify({ok:true});}
    const query=message.sql;let rows=[],affected=0;
    if(/seller_code/.test(query)){
      assert.match(query,/CAST\(\? AS varchar\(4\)\)/);
      assert.equal(message.values[0],'0123');rows=[{LINEID:'9',seller_code:'0123'}];
    }else if(/SELECT LINEID FROM dbo.Aquila_Seller/.test(query))rows=[{LINEID:'9'}];
    else if(/sp_getapplock/.test(query))rows=[{result:0}];
    else if(/SELECT CUSTOMER_ID,CUSTOMER_NAME/.test(query)&&this.existing)
      rows=[{CUSTOMER_ID:'STORE',CUSTOMER_NAME:'Store',SELLER_ID:'SUB',CREATED_BY:'seller',INVOICE_TYPE:this.invoiceType,
        INVOICE_NUMBER:null,STATUS:'ORDERED',TOTAL_AMOUNT:20,DISCOUNT:0,STORE_DISCOUNT:0,DocumentDate:'2026-12-08'}];
    else if(/SELECT ITEM_ID,DESCRIPTION,BATCH/.test(query)&&this.existing)
      rows=[{ITEM_ID:'SKU',DESCRIPTION:'Product',BATCH:'DEFAULT',CS:0,SW:0,IT:2,CS_AMOUNT:0,SW_AMOUNT:0,IT_AMOUNT:20}];
    else if(/SELECT COUNT\(\*\).*Aquila_Sales_Order_Transactions/.test(query))rows=[{count:0}];
    else if(/SELECT C.CATEGORY,C.DISCOUNT/.test(query))rows=[{CATEGORY:'RETAIL',DISCOUNT:'0'}];
    else if(/WITH Products AS/.test(query))rows=[{ITEM_TIER:'RETAIL',ITEMID:'SKU',DESCRIPTION:'Product',BRAND:'',VARIANT:'',CASE_COST:120,ITEM_COST:10,ITEMS_PER_CASE:12,ITEMS_PER_SW:6,TAX:0}];
    else if(/SELECT NAME FROM dbo.Aquila_COMPANY/.test(query))rows=[{NAME:'Company'}];
    else if(/SELECT CUSTOMER_NAME FROM dbo.Aquila_Customers/.test(query))rows=[{CUSTOMER_NAME:'Store'}];
    else if(/SELECT DISTINCT LTRIM\(RTRIM\(WEEK_NUMBER/.test(query))rows=[{week:'1'}];
    else if(/SELECT TOP 1 1 FROM dbo.Aquila_Coverage/.test(query))rows=[{covered:1}];
    else if(/SELECT LINE_ID,BATCH,CS,SW,IT/.test(query))rows=[{LINE_ID:'1',BATCH:'BATCH',CS:1,SW:0,IT:0,ITEM_PER_CASE:12,ITEM_PER_SW:6}];
    else if(/^\s*(INSERT|UPDATE)/.test(query))affected=1;
    return JSON.stringify({ok:true,rows,affected});
  }
}

test('the existing PHP booking rules write business tables without creating Azure receipt tables',async()=>{
  const db=new BusinessDatabase();
  const result=await runBusinessHandler(input(),db);
  assert.equal(result.ok,true);assert.equal(result.receipt.orderId,'20123261208090000');
  assert.equal(result.receipt.total,20);assert.equal(result.receipt.lines[0].quantity,2);
  const writes=db.messages.filter(message=>/^\s*INSERT/.test(message.sql||''));
  assert.equal(writes.length,2);
  assert.match(writes[0].sql,/Aquila_Sales_Order_Details/);
  assert.match(writes[1].sql,/Aquila_Sales_Order_Transactions/);
  assert.equal(writes[1].values[3],'PORTAL');
  assert.equal(db.messages.some(message=>/DMS_Mobile_Orders/.test(message.sql||'')),false);
  assert.equal(db.messages.filter(message=>message.operation==='commit').length,1);
});

test('invoice processing keeps the existing batch conversion, invoice, ledger and stock rules',async()=>{
  const db=new BusinessDatabase(),request=input();
  request.body.mode='pick';request.body.invoiceNumber='CS012320261208090000';
  const result=await runBusinessHandler(request,db);
  assert.equal(result.receipt.total,20);
  assert.equal(result.receipt.invoiceNumber,'CS012320261208090000');
  const stock=db.messages.find(message=>/UPDATE dbo.Aquila_Van_Inventory SET/.test(message.sql||''));
  assert.deepEqual(stock.values.slice(0,4),[0,1,4,10]);
  const writes=db.messages.filter(message=>/^\s*INSERT/.test(message.sql||''));
  assert.equal(writes.length,4);
  assert.equal(writes.some(message=>/Aquila_Invoice_lines/.test(message.sql)),true);
  assert.equal(writes.some(message=>/Aquila_Stock_Ledger/.test(message.sql)),true);
  assert.equal(writes.find(message=>/Aquila_Sales_Order_Transactions/.test(message.sql)).values[3],'MOBILE');
  assert.equal(db.messages.filter(message=>message.operation==='commit').length,1);
});

test('insufficient stock rolls back an invoice instead of acknowledging partial lines',async()=>{
  const db=new BusinessDatabase(),request=input();
  request.body.mode='pick';request.body.invoiceNumber='CS012320261208090000';request.body.lines[0].quantity=13;
  await assert.rejects(runBusinessHandler(request,db),/Insufficient convertible stock/);
  assert.equal(db.messages.some(message=>message.operation==='commit'),false);
  assert.equal(db.messages.some(message=>message.operation==='rollback'),true);
});

test('a lost response retries the same persisted booking without inserting another order',async()=>{
  const db=new BusinessDatabase(true);
  const result=await runBusinessHandler(input(),db);
  assert.equal(result.receipt.orderId,'20123261208090000');
  assert.equal(result.receipt.recoveredFromBusinessTables,true);
  assert.equal(db.messages.some(message=>/^\s*(INSERT|UPDATE|DELETE)/.test(message.sql||'')),false);
});

test('a PORTAL booking retry recovers without inserting another order',async()=>{
  const db=new BusinessDatabase(true,'PORTAL');
  const result=await runBusinessHandler(input(),db);
  assert.equal(result.receipt.recoveredFromBusinessTables,true);
  assert.equal(db.messages.some(message=>/^\s*(INSERT|UPDATE|DELETE)/.test(message.sql||'')),false);
});

test('changed contents of an existing business ID fail without changing stock or orders',async()=>{
  const db=new BusinessDatabase(true),request=input();request.body.lines[0].quantity=3;
  await assert.rejects(runBusinessHandler(request,db),/different quantities/);
  assert.equal(db.messages.some(message=>/^\s*(INSERT|UPDATE|DELETE)/.test(message.sql||'')),false);
  assert.equal(db.messages.some(message=>message.operation==='rollback'),true);
});
