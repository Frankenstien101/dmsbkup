<?php
declare(strict_types=1);
require_once __DIR__.'/transaction_date.php';

function mobileInstallStoreRequests(PDO $db): void {
    $db->exec("IF OBJECT_ID('dbo.DMS_Seller_Store_Requests','U') IS NULL
        CREATE TABLE dbo.DMS_Seller_Store_Requests(
            CompanyId varchar(150) NOT NULL, SiteId varchar(150) NOT NULL,
            RequestId varchar(100) NOT NULL, SellerLogin varchar(500) NOT NULL,
            SellerId varchar(500) NOT NULL, SellerSubId varchar(100) NOT NULL,
            SellerName nvarchar(500) NOT NULL, CustomerId varchar(150) NOT NULL,
            CustomerName nvarchar(500) NOT NULL, Address nvarchar(500) NOT NULL,
            RequestType varchar(30) NOT NULL, DesiredWeeks varchar(30) NOT NULL,
            DesiredDays varchar(100) NOT NULL, TransactionDate date NOT NULL,
            Status varchar(30) NOT NULL DEFAULT 'PENDING', PayloadHash char(64) NOT NULL,
            CreatedAt datetime2(3) NOT NULL DEFAULT SYSUTCDATETIME(), CancelledAt datetime2(3) NULL,
            CONSTRAINT PK_DMS_Seller_Store_Requests PRIMARY KEY(CompanyId,SiteId,RequestId),
            CONSTRAINT CK_DMS_Seller_Store_Request_Type CHECK(RequestType IN ('DELETE','TRANSFER_SCHEDULE')),
            CONSTRAINT CK_DMS_Seller_Store_Request_Status CHECK(Status IN ('PENDING','CANCELLED'))
        )");
}

function mobileStoreRequestSchedule(array $body): array {
    $type = (string)($body['requestType'] ?? '');
    $weeks = $body['weeks'] ?? []; $days = $body['days'] ?? [];
    $weekOptions = ['1','2','3','4','5'];
    $dayOptions = ['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'];
    if (!in_array($type,['DELETE','TRANSFER_SCHEDULE'],true) || !is_array($weeks) || !is_array($days)) {
        throw new InvalidArgumentException('Select a valid store request type.');
    }
    foreach ($weeks as $week) if (!is_string($week) || !in_array($week,$weekOptions,true)) throw new InvalidArgumentException('Select valid desired weeks.');
    foreach ($days as $day) if (!is_string($day) || !in_array($day,$dayOptions,true)) throw new InvalidArgumentException('Select valid desired days.');
    $weeks = array_values(array_intersect($weekOptions,$weeks));
    $days = array_values(array_intersect($dayOptions,$days));
    if ($type==='TRANSFER_SCHEDULE' && (!$weeks || !$days)) throw new InvalidArgumentException('Select at least one desired week and day.');
    if ($type==='DELETE' && ($weeks || $days)) throw new InvalidArgumentException('Deletion requests do not have a desired schedule.');
    return [$type,implode(',',$weeks),implode(',',$days)];
}

function mobileStoreRequests(PDO $db, array $me): array {
    $query=$db->prepare("SELECT RequestId id,CustomerId customer,RequestType requestType,
        DesiredWeeks weeks,DesiredDays days,CONVERT(char(10),TransactionDate,23) date,Status status
        FROM dbo.DMS_Seller_Store_Requests WHERE CompanyId=? AND SiteId=? AND SellerLogin=?
        AND (Status='PENDING' OR CreatedAt>=DATEADD(day,-15,SYSUTCDATETIME())) ORDER BY CreatedAt DESC,RequestId");
    $query->execute([$me['companyId'],$me['siteId'],$me['sellerLogin']]);
    $rows=$query->fetchAll(PDO::FETCH_ASSOC); $query->closeCursor();
    foreach ($rows as &$row) {
        $row['weeks']=$row['weeks']===''?[]:explode(',',$row['weeks']);
        $row['days']=$row['days']===''?[]:explode(',',$row['days']);
    }
    unset($row);
    return $rows;
}

// Cancellation is monotonic: a late or retried save cannot reopen a cancelled request.
// Neither request type changes customer master or coverage automatically.
function mobileSaveStoreRequest(PDO $db, array $me, array $body, bool $cancel=false): array {
    $id=(string)($body['requestId'] ?? ''); $customer=trim((string)($body['customer'] ?? ''));
    if (!preg_match('/^SSR-[A-Za-z0-9-]{16,90}$/D',$id) || $customer==='' || strlen($customer)>150) {
        throw new InvalidArgumentException('Select a store and supply a valid store request.');
    }
    list($type,$weeks,$days)=mobileStoreRequestSchedule($body);
    $date=mobileTransactionDate($body);
    $hash=hash('sha256',json_encode([$customer,$type,$weeks,$days,$date]));
    $owns=!$db->inTransaction();
    if ($owns) $db->beginTransaction();
    try {
        $query=$db->prepare("SELECT SellerLogin,PayloadHash,Status FROM dbo.DMS_Seller_Store_Requests WITH(UPDLOCK,HOLDLOCK)
            WHERE CompanyId=? AND SiteId=? AND RequestId=?");
        $query->execute([$me['companyId'],$me['siteId'],$id]);
        $saved=$query->fetch(PDO::FETCH_ASSOC); $query->closeCursor();
        if ($saved) {
            if (!hash_equals((string)$saved['SellerLogin'],(string)$me['sellerLogin']) || !hash_equals((string)$saved['PayloadHash'],$hash)) {
                throw new InvalidArgumentException('This store request was already saved with different details.');
            }
            if ($cancel && $saved['Status']!=='CANCELLED') {
                $query=$db->prepare("UPDATE dbo.DMS_Seller_Store_Requests SET Status='CANCELLED',CancelledAt=SYSUTCDATETIME()
                    WHERE CompanyId=? AND SiteId=? AND RequestId=?");
                $query->execute([$me['companyId'],$me['siteId'],$id]); $query->closeCursor();
            }
            if ($owns) $db->commit();
            return ['id'=>$id,'status'=>$cancel?'CANCELLED':$saved['Status'],'duplicate'=>true];
        }
        $query=$db->prepare("SELECT c.CUSTOMER_NAME,c.ADDRESS,s.SELLER_NAME FROM dbo.Aquila_Customers c
            INNER JOIN dbo.Aquila_Seller s ON s.COMPANY_ID=c.COMPANY_ID AND s.SITE_ID=c.SITE_ID
            WHERE c.COMPANY_ID=? AND c.SITE_ID=? AND c.STORE_CODE=? AND s.SELLER_ID=?
            AND LTRIM(RTRIM(s.SELLER_LOGIN))=? AND EXISTS(SELECT 1 FROM dbo.Aquila_Coverage v
                WHERE v.COMPANY_ID=c.COMPANY_ID AND v.SITE_ID=c.SITE_ID AND v.CUSTOMER_ID=c.STORE_CODE
                AND v.SELLER_ID=? AND v.STATUS='ACTIVE')");
        $query->execute([$me['companyId'],$me['siteId'],$customer,$me['sellerId'],$me['sellerLogin'],$me['sellerSubId']]);
        $stores=$query->fetchAll(PDO::FETCH_ASSOC); $query->closeCursor();
        if (count($stores)!==1) throw new InvalidArgumentException('This store is not assigned to your seller account.');
        $store=$stores[0];
        $query=$db->prepare('INSERT INTO dbo.DMS_Seller_Store_Requests
            (CompanyId,SiteId,RequestId,SellerLogin,SellerId,SellerSubId,SellerName,CustomerId,CustomerName,Address,
             RequestType,DesiredWeeks,DesiredDays,TransactionDate,Status,PayloadHash,CancelledAt)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,CASE WHEN ?=1 THEN SYSUTCDATETIME() ELSE NULL END)');
        $query->execute([$me['companyId'],$me['siteId'],$id,$me['sellerLogin'],$me['sellerId'],$me['sellerSubId'],
            $store['SELLER_NAME'],$customer,$store['CUSTOMER_NAME'],(string)$store['ADDRESS'],
            $type,$weeks,$days,$date,$cancel?'CANCELLED':'PENDING',$hash,$cancel?1:0]);
        $query->closeCursor();
        if ($owns) $db->commit();
        return ['id'=>$id,'status'=>$cancel?'CANCELLED':'PENDING','duplicate'=>false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
