MOBILE DMS - STANDALONE VERCEL BACKUP API

Move this ENTIRE vercel-mobile-backup folder to the new project. Do not move
only its api subfolder: package.json, lib, handlers, and public are required.
Do not copy node_modules. Vercel installs the pinned dependencies automatically.

DEPLOY
1. Open this folder as the project root and add it to your new Git repository.
2. Import that repository into Vercel. Framework preset: Other. Node: 24.x.
3. Add these Vercel server environment variables before deployment:
   AZURE_SQL_SERVER        Existing Azure SQL hostname, without tcp: or ,1433
   AZURE_SQL_DATABASE      Existing Azure database name
   AZURE_SQL_USER          Existing SQL username
   AZURE_SQL_PASSWORD      Existing SQL password
   DMS_MOBILE_SIGNING_KEY  Exact existing production Mobile DMS signing key
4. Ensure the Azure SQL firewall permits the Vercel deployment's outbound IPs.
5. Deploy. Open /api/sync?action=health to verify database availability.

The signing key is the returned string in the production IIS file:
mobile dms/backend/private/signing-key.php
Enter only that string, without PHP code or surrounding quotes. Do not commit
it or database passwords to Git. No credentials are included in this folder.

RUNTIME
Vercel runs api/sync.mjs as a Node.js function. No IIS or installed PHP server
is needed. An included PHP WebAssembly dependency executes the existing DMS
business handlers; Node's mssql driver makes encrypted Azure SQL connections.
The copied PHP files are internal business rules, not public PHP endpoints.

API
GET  /api/sync?action=health
POST /api/sync?action=order
POST /api/sync?action=remittance-save
POST /api/sync?action=van-lock
POST /api/sync?action=van-accept
POST /api/sync?action=van-reject
POST /api/sync?action=van-unload
POST /api/sync?action=van-proposal-save
POST /api/sync?action=store-create

Health advertises only operations whose required tables already exist in Azure.
Store enrollment accepts no photos. File-bearing requests, PQR, GPS routes,
and actions needing missing Azure tables are rejected and must stay on-device.
No tables are created. Your Azure-to-local worker is not changed.

Transaction requests require Content-Type: application/json, a Bearer backup
credential signed by the existing local mobile key, and X-DMS-Device-ID.
The credential binds company/site/van/login, seller LINEID, seller code, device,
and expiry. Azure has no seller_code or ROUTE_DEVICE_ID columns, so these must
come from a signed local credential rather than trusting client-supplied codes.

Van unload requests must include sku, batch, itemsPerCase and itemsPerSw for
each inventory item. The backup maps business identity to Azure's own LINE_ID;
it never assumes physical IDs are the same in the two databases.

MOBILE CONNECTION - NEXT STEP
Deploying this folder alone does not change the currently installed mobile app.
Once the Vercel URL is known, mobile routing can be connected to /api/sync:
verify internet, try IIS five times while internet remains available, then use
this API. Try IIS again at the start of the next Sync. Do not switch servers
blindly after a failed POST because its first server may have committed it.
The integration/mobile-fallback.patch preserves the prepared mobile changes
for that next step. It is not applied by Vercel and is not part of the API.

VERIFICATION
npm ci
npm run build
npm test

Local checks passed for the Node entry point, the bundled runtime, booking and
invoice processing, stock rollback, retry identity, authentication, and file
rejection. Read-only Node connectivity to the real Azure database also passed.
No live business writes or Vercel deployment were performed.

Internal handler snapshots are listed with SHA-256 hashes in handlers/manifest.json.
To refresh from the parent DMS checkout, use tools/snapshot-handlers.mjs there.
Do not run that refresh after moving this folder into an unrelated project.

Dependencies retain their upstream licenses, including GPL-2.0-or-later for
the PHP WebAssembly packages. See their installed package LICENSE files.
