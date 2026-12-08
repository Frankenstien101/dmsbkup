<?php
declare(strict_types=1);
require_once __DIR__ . '/transaction_date.php';

function mobileStoreRelocation(PDO $db, array $me, array $account, array $body): array
{
    $id = (string)($body['requestId'] ?? '');
    $customer = trim((string)($body['customer'] ?? ''));
    $address = trim((string)($body['address'] ?? ''));
    $seller = trim((string)$account['SELLER_SUB_ID']);
    if (!preg_match('/^RL-[A-Za-z0-9-]{16,80}$/D',$id) || $customer==='' || $seller==='' ||
        $address==='' || strlen($address)>500) throw new InvalidArgumentException('Invalid store relocation details.');
    foreach (['latitude'=>90,'longitude'=>180,'accuracy'=>50] as $field=>$limit) {
        if (!isset($body[$field]) || !is_numeric($body[$field]) || !is_finite((float)$body[$field]) ||
            abs((float)$body[$field])>$limit) throw new InvalidArgumentException('Relocation requires accurate GPS coordinates.');
    }
    if ((float)$body['accuracy']<0 || empty($body['capturedAt']) || strtotime((string)$body['capturedAt'])===false)
        throw new InvalidArgumentException('Relocation capture details are missing.');
    $normalized = [$customer,$address,(float)$body['latitude'],(float)$body['longitude'],
        (float)$body['accuracy'],(string)$body['capturedAt'],$body['oldLatitude'] ?? null,$body['oldLongitude'] ?? null];
    $hash = hash('sha256',json_encode($normalized));
    $owns = !$db->inTransaction();
    if ($owns) $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT SellerLogin,PayloadHash,LocationLineId FROM dbo.DMS_Mobile_Relocations WITH(UPDLOCK,HOLDLOCK) WHERE CompanyId=? AND SiteId=? AND RequestId=?');
        $query->execute([$me['companyId'],$me['siteId'],$id]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($saved) {
            if (!hash_equals((string)$saved['SellerLogin'],(string)$me['sellerLogin']) || !hash_equals((string)$saved['PayloadHash'],$hash))
                throw new InvalidArgumentException('This relocation request was already saved with different details.');
            if ($owns) $db->commit();
            return ['id'=>$id,'lineId'=>(int)$saved['LocationLineId'],'duplicate'=>true];
        }
        $query = $db->prepare("SELECT c.STORE_CODE FROM dbo.Aquila_Customers c WHERE c.COMPANY_ID=? AND c.SITE_ID=? AND c.STORE_CODE=? AND EXISTS(SELECT 1 FROM dbo.Aquila_Coverage v WHERE v.COMPANY_ID=c.COMPANY_ID AND v.SITE_ID=c.SITE_ID AND v.CUSTOMER_ID=c.STORE_CODE AND v.SELLER_ID=? AND v.STATUS='ACTIVE')");
        $query->execute([$me['companyId'],$me['siteId'],$customer,$seller]);
        $matches = $query->fetchAll(PDO::FETCH_COLUMN);
        $query->closeCursor();
        if (count($matches)!==1) throw new InvalidArgumentException('This store is not assigned to your seller account.');
        // Only enqueue a pending request. The existing portal owns customer updates.
        $query = $db->prepare("SET NOCOUNT ON; DECLARE @created TABLE(LineId int); INSERT INTO dbo.Aquila_Recapture_Location_Logs(COMPANY_ID,SITE_ID,STORE_CODE,LATITUDE,LONGITUDE,ADDRESS,STATUS,DATE_PROCESS) OUTPUT INSERTED.LINEID INTO @created VALUES(?,?,?,?,?,?,'0',?); SELECT LineId FROM @created;");
        $query->execute([$me['companyId'],$me['siteId'],$customer,$body['latitude'],$body['longitude'],$address,mobileTransactionDate($body)]);
        $line = (int)$query->fetchColumn();
        $query->closeCursor();
        if (!$line) throw new RuntimeException('Relocation request was not recorded.');
        $query = $db->prepare('INSERT INTO dbo.DMS_Mobile_Relocations(CompanyId,SiteId,RequestId,SellerLogin,PayloadHash,LocationLineId) VALUES(?,?,?,?,?,?)');
        $query->execute([$me['companyId'],$me['siteId'],$id,$me['sellerLogin'],$hash,$line]);
        $query->closeCursor();
        if ($owns) $db->commit();
        return ['id'=>$id,'lineId'=>$line,'duplicate'=>false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
