import assert from 'node:assert/strict';
import {azurePool,SqlSession} from '../lib/sql-session.mjs';
import {databaseCapabilities} from '../lib/capabilities.mjs';

const pool=await azurePool();
try{
  const session=new SqlSession(pool);
  const {rows}=await session.query('SELECT CAST(? AS decimal(18,2)) Amount, CONVERT(char(10),CAST(? AS date),23) DocumentDate, CAST(? AS bigint) RowId',
    [123.45,'2026-12-08','9007199254740993']);
  assert.equal(Number(rows[0].Amount),123.45);
  assert.equal(rows[0].DocumentDate,'2026-12-08');
  assert.equal(String(rows[0].RowId),'9007199254740993');
  console.log(JSON.stringify({ok:true,readOnly:true,...await databaseCapabilities(session)}));
}finally{await pool.close();}
