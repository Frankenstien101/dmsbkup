const orderTables=['Aquila_Sales_Order_Transactions','Aquila_Sales_Order_Details','Aquila_Invoice_lines',
  'Aquila_Recon_BO','Aquila_Van_Inventory','Aquila_Stock_Ledger','Aquila_Scheme_Counter','Aquila_Scheme_Grant_Details'];
const loadingTables=['Aquila_Van_Loading_Transaction','Aquila_Van_Loading_Details','Aquila_Van_Inventory','Aquila_Stock_Ledger'];
export const requirements={
  order:orderTables,
  'booking-cancel':['DMS_Mobile_Orders',...orderTables],
  'remittance-save':['Aquila_Remittances','Aquila_Remittances_Transaction','Aquila_Recon_Transaction'],
  'van-lock':loadingTables,'van-accept':loadingTables,'van-reject':loadingTables,
  'van-unload':['Aquila_Van_Return_Transaction','Aquila_Return_Stock_Detailed','Aquila_Van_Inventory','Aquila_ProductMaster'],
  'van-proposal-save':loadingTables,
  'store-create':['Aquila_Customers_Temp','Aquila_Customers','Aquila_Coverage','Aquila_Customer_Channel'],
  'store-relocate':['DMS_Mobile_Relocations','Aquila_Recapture_Location_Logs','Aquila_Customers','Aquila_Coverage'],
  'store-request-save':['DMS_Seller_Store_Requests','Aquila_Customers','Aquila_Coverage'],
  'store-request-cancel':['DMS_Seller_Store_Requests','Aquila_Customers','Aquila_Coverage'],
};
export function availableActions(tables){
  const present=new Set(tables);
  return Object.entries(requirements).filter(([,required])=>required.every(table=>present.has(table))).map(([action])=>action);
}
export async function databaseCapabilities(session){
  const {rows}=await session.query("SELECT name FROM sys.tables WHERE schema_id=SCHEMA_ID('dbo')");
  const tables=rows.map(row=>row.name);
  return {actions:availableActions(tables),hasReceiptTable:tables.includes('DMS_Mobile_Orders')};
}
