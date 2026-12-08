import {azurePool,SqlSession} from '../lib/sql-session.mjs';
import {verifySellerToken,containsFiles,signingKey} from '../lib/security.mjs';
import {databaseCapabilities} from '../lib/capabilities.mjs';
import {runBusinessHandler} from '../lib/php-runtime.mjs';

const service={service:'dms-azure-backup',apiVersion:1,databaseSource:'azure'};
function reply(response,status,result){
  response.statusCode=status;
  response.setHeader('Content-Type','application/json; charset=utf-8');
  response.setHeader('Cache-Control','no-store');
  response.setHeader('X-Content-Type-Options','nosniff');
  response.end(JSON.stringify({...service,...result}));
}

export default async function handler(request,response){
  let session;
  try{
    const action=new URL(request.url,'https://backup.invalid').searchParams.get('action')||'health';
    if(!['GET','POST'].includes(request.method))return reply(response,405,{ok:false,message:'Method not allowed.'});
    if(action==='health'){
      if(request.method!=='GET')return reply(response,405,{ok:false,message:'Use GET for health.'});
      signingKey();session=new SqlSession(await azurePool());
      const capabilities=await databaseCapabilities(session);
      return reply(response,200,{ok:true,actions:capabilities.actions});
    }
    if(request.method!=='POST')return reply(response,405,{ok:false,message:'Use POST for transactions.'});
    const me=verifySellerToken(request.headers.authorization);
    const raw=typeof request.body==='string'?request.body:JSON.stringify(request.body??null);
    if(Buffer.byteLength(raw)>2*1024*1024)return reply(response,413,{ok:false,message:'Table transaction is too large.'});
    let body;
    try{body=JSON.parse(raw);}catch{return reply(response,400,{ok:false,message:'Invalid JSON body.'});}
    if(!body||Array.isArray(body)||typeof body!=='object'||containsFiles(body))
      return reply(response,422,{ok:false,message:'Only table data is accepted. Files and routes stay on the phone.'});
    session=new SqlSession(await azurePool());
    const capabilities=await databaseCapabilities(session);
    if(!capabilities.actions.includes(action))
      return reply(response,409,{ok:false,code:'LOCAL_ONLY',message:'This operation requires tables unavailable on Azure and stays on the phone.'});
    const {rows}=await session.query(`SELECT LINEID,SELLER_SUB_ID,DEFAULT_WH,STATUS
      FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LTRIM(RTRIM(SELLER_LOGIN))=?`,
    [me.companyId,me.siteId,me.sellerId,me.sellerLogin]);
    if(rows.length!==1||!['ACTIVE','1','A'].includes(String(rows[0].STATUS).trim().toUpperCase()))
      return reply(response,403,{ok:false,message:'Seller account is not active on Azure.'});
    const device=String(request.headers['x-dms-device-id']||'');
    if(!/^[a-f0-9]{32}$/.test(device)||me.deviceId!==device||
      !/^(?!0000)[0-9]{4}$/.test(me.sellerCode||'')||String(rows[0].LINEID)!==me.sellerLineId)
      return reply(response,403,{ok:false,message:'User registered to other device, Inform administrator to clear device id.'});
    rows[0].seller_code=me.sellerCode;
    me.sellerSubId=String(rows[0].SELLER_SUB_ID).trim();
    if(action==='van-unload'){
      if(!Array.isArray(body.items)||!body.items.length||body.items.length>3000)
        return reply(response,422,{ok:false,message:'Invalid unload items.'});
      const items=[];
      for(const item of body.items){
        if(typeof item.sku!=='string'||typeof item.batch!=='string')
          return reply(response,409,{ok:false,message:'Unload inventory identity is unavailable. This request remains on the phone.'});
        const matches=await session.query(`SELECT LINE_ID,ITEM_PER_CASE,ITEM_PER_SW FROM dbo.Aquila_Van_Inventory
          WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND ITEM_ID=? AND COALESCE(BATCH,'')=?`,
        [me.companyId,me.siteId,me.sellerId,item.sku,item.batch]);
        if(matches.rows.length!==1||Number(matches.rows[0].ITEM_PER_CASE)!==item.itemsPerCase||Number(matches.rows[0].ITEM_PER_SW)!==item.itemsPerSw)
          return reply(response,409,{ok:false,message:'Azure unload stock identity or packing differs. This request remains on the phone.'});
        items.push({...item,lineId:Number(matches.rows[0].LINE_ID)});
      }
      body={...body,items};
    }
    const result=await runBusinessHandler({action,me,account:rows[0],body,hasReceiptTable:capabilities.hasReceiptTable},session);
    return reply(response,200,result);
  }catch(error){
    console.error('Backup request failed',error.code||error.name);
    return reply(response,error.status||503,{ok:false,message:error.status?error.message:'Azure backup is temporarily unavailable. Your work remains on the phone.'});
  }finally{if(session)await session.rollback();}
}
