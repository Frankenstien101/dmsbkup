import sql from 'mssql';

export function bindSql(text,values){
  let index=0,quoted=false,result='';
  for(let position=0;position<text.length;position++){
    const character=text[position];
    if(character==="'"){
      result+=character;
      if(quoted&&text[position+1]==="'"){result+=text[++position];continue;}
      quoted=!quoted;continue;
    }
    result+=character==='?'&&!quoted?`@p${index++}`:character;
  }
  if(index!==values.length)throw Error('SQL parameter count does not match.');
  return result;
}

export class SqlSession{
  constructor(pool){this.pool=pool;this.transaction=null;this.isolation=sql.ISOLATION_LEVEL.READ_COMMITTED;}
  async message(message){
    try{
      const input=JSON.parse(message);
      switch(input.operation){
        case 'begin':
          if(this.transaction)throw Error('A transaction is already active.');
          this.transaction=new sql.Transaction(this.pool);
          try{await this.transaction.begin(this.isolation);}catch(error){this.transaction=null;throw error;}
          return JSON.stringify({ok:true});
        case 'commit':
          if(!this.transaction)throw Error('No transaction is active.');
          await this.transaction.commit();this.transaction=null;
          return JSON.stringify({ok:true});
        case 'rollback':
          await this.rollback();return JSON.stringify({ok:true});
        case 'query':return JSON.stringify({ok:true,...await this.query(input.sql,input.values||[])});
        default:throw Error('Unsupported database operation.');
      }
    }catch(error){
      console.error('Azure SQL operation failed',error.code||error.name,error.number||'');
      return JSON.stringify({ok:false,error:'Azure could not complete this transaction. Nothing is acknowledged; retry Sync.'});
    }
  }
  async query(text,values=[]){
    if(/^SET TRANSACTION ISOLATION LEVEL (SERIALIZABLE|READ COMMITTED|SNAPSHOT)$/i.test(text.trim())){
      const level=text.trim().split('LEVEL ')[1].replace(' ','_');
      this.isolation=sql.ISOLATION_LEVEL[level];return {rows:[],affected:0};
    }
    if(/\b(?:CREATE|ALTER|DROP|TRUNCATE)\s+(?:TABLE|DATABASE|PROCEDURE|TRIGGER|INDEX)\b/i.test(text))
      throw Error('Schema changes are prohibited on the backup endpoint.');
    const request=this.transaction?new sql.Request(this.transaction):this.pool.request();
    for(let index=0;index<values.length;index++){
      const value=values[index];
      const type=typeof value==='boolean'?sql.Bit:typeof value==='number'
        ?(Number.isInteger(value)&&Math.abs(value)<=2147483647?sql.Int:sql.Decimal(38,10)):sql.NVarChar(sql.MAX);
      request.input(`p${index}`,type,value==null?null:value);
    }
    const result=await request.query('SET LOCK_TIMEOUT 5000; SET DATEFORMAT ymd; '+bindSql(text,values));
    const rows=(result.recordsets||[]).find(recordset=>recordset.columns&&Object.keys(recordset.columns).length)||[];
    // Match PDO SQLSRV date strings. Keep bigint IDs as strings.
    for(const row of rows)for(const key of Object.keys(row))if(row[key] instanceof Date){
      const type=rows.columns?.[key]?.type;
      row[key]=row[key].toISOString().replace('T',' ').replace(/Z$/,'');
      if(type===sql.Date)row[key]=row[key].slice(0,10);
    }
    return {rows,affected:(result.rowsAffected||[]).reduce((sum,count)=>sum+count,0)};
  }
  async rollback(){
    if(!this.transaction)return;
    const transaction=this.transaction;this.transaction=null;
    try{await transaction.rollback();}catch(error){if(error.code!=='ENOTBEGUN'&&error.code!=='EABORT')throw error;}
  }
}

let connecting;
export function azurePool(){
  if(!connecting){
    for(const name of ['AZURE_SQL_SERVER','AZURE_SQL_DATABASE','AZURE_SQL_USER','AZURE_SQL_PASSWORD'])
      if(!process.env[name])throw Error(`Set ${name} in Vercel environment variables.`);
    const pool=new sql.ConnectionPool({
      server:process.env.AZURE_SQL_SERVER,database:process.env.AZURE_SQL_DATABASE,
      user:process.env.AZURE_SQL_USER,password:process.env.AZURE_SQL_PASSWORD,
      port:1433,connectionTimeout:10000,requestTimeout:20000,
      options:{encrypt:true,trustServerCertificate:false,useUTC:true,abortTransactionOnError:true},
      pool:{max:3,min:0,idleTimeoutMillis:10000},
    });
    pool.on('error',error=>console.error('Azure SQL pool',error.code||error.name));
    connecting=pool.connect().catch(error=>{connecting=null;throw error;});
  }
  return connecting;
}
