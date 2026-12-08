import {createHmac,timingSafeEqual} from 'node:crypto';
import config from './server-config.mjs';

export function signingKey(){
  const key=config.signingKey;
  if(!key||key.length<32)throw Error('The backend mobile signing key is missing or invalid.');
  return key;
}
export function signature(value,key=signingKey()){
  return createHmac('sha256',key).update(value).digest('base64url');
}
export function validSignature(value,signed,key=signingKey()){
  if(typeof signed!=='string')return false;
  const expected=Buffer.from(signature(value,key));const supplied=Buffer.from(signed);
  return expected.length===supplied.length&&timingSafeEqual(expected,supplied);
}
export function verifySellerToken(authorization,now=Date.now(),key=signingKey()){
  const match=/^Bearer (\S+)$/i.exec(authorization||'');
  const parts=match?.[1].split('.');
  if(parts?.length!==2||!validSignature(parts[0],parts[1],key))throw Object.assign(Error('Invalid seller session.'),{status:401});
  let payload;
  try{payload=JSON.parse(Buffer.from(parts[0],'base64url').toString('utf8'));}catch{throw Object.assign(Error('Invalid seller session.'),{status:401});}
  if(!Number.isFinite(payload.exp)||payload.exp<Math.floor(now/1000)||
    ['companyId','siteId','sellerId','sellerLogin'].some(name=>typeof payload[name]!=='string'||!payload[name].trim()))
    throw Object.assign(Error('Seller session expired or incomplete. Sign in on the local server.'),{status:401});
  return payload;
}
export function containsFiles(value){
  if(typeof value==='string')return /^data:.*;base64,/i.test(value)||/^(?:file|content):\/\//i.test(value);
  if(!value||typeof value!=='object')return false;
  return Object.entries(value).some(([key,item])=>
    /^(?:photo\d*|photos|image\d*|images|base64|before|after|segments|file|files|uri)$/i.test(key)&&item!=null||containsFiles(item));
}
