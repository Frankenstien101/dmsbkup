import test from 'node:test';
import assert from 'node:assert/strict';
import {signature,verifySellerToken,containsFiles} from '../lib/security.mjs';
import {availableActions} from '../lib/capabilities.mjs';
import {bindSql} from '../lib/sql-session.mjs';

test('backup accepts only the original signed seller identity and unexpired credentials',()=>{
  const key='test-signing-key-for-isolated-security-test';
  const claims={companyId:'1',siteId:'2',sellerId:'VAN',sellerLogin:'seller',exp:2000};
  const body=Buffer.from(JSON.stringify(claims)).toString('base64url');
  const token=body+'.'+signature(body,key);
  assert.deepEqual(verifySellerToken('Bearer '+token,1000000,key),claims);
  assert.throws(()=>verifySellerToken('Bearer '+token,3000000,key),/expired/);
  assert.throws(()=>verifySellerToken('Bearer '+token+'x',1000000,key),/Invalid/);
  assert.throws(()=>verifySellerToken('Bearer '+token,1000000,key+'x'),/Invalid/);
});

test('file-bearing requests are rejected even inside nested data',()=>{
  assert.equal(containsFiles({lines:[{sku:'A',quantity:1}]}),false);
  assert.equal(containsFiles({image1:{base64:'abc'}}),true);
  assert.equal(containsFiles({nested:{hidden:'content://picture'}}),true);
  assert.equal(containsFiles({hidden:'data:image/jpeg;base64,AAAA'}),true);
  assert.equal(containsFiles({segments:[]}),true);
});

test('actions requiring absent Azure tables are never advertised',()=>{
  assert.deepEqual(availableActions([]),[]);
  const actions=availableActions(['Aquila_Remittances','Aquila_Remittances_Transaction','Aquila_Recon_Transaction']);
  assert.deepEqual(actions,['remittance-save']);
  assert.equal(actions.includes('store-relocate'),false);
});

test('SQL values remain parameters and quoted question marks remain literals',()=>{
  assert.equal(bindSql("SELECT '?' literal, 'it''s ?' escaped WHERE A=? AND B=?",['x','y']),
    "SELECT '?' literal, 'it''s ?' escaped WHERE A=@p0 AND B=@p1");
  assert.throws(()=>bindSql('SELECT ?',[]),/count/);
});
