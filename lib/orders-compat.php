<?php
declare(strict_types=1);

// Azure has the business tables but no DMS_Mobile_Orders receipt table.
// Use the same durable business IDs and validate persisted quantities/prices
// on a retry. Never invent another invoice or consume stock twice.
function backupReceiptStatement(AzureBackupPDO $db, string $sql, array $values): ?array {
    if (stripos($sql,'dbo.DMS_Mobile_Orders')===false) return null;
    if (!empty($GLOBALS['backupHasReceiptTable'])) return null;
    if (preg_match('/^\s*INSERT\s+INTO\s+dbo\.DMS_Mobile_Orders/i',$sql)) return ['rows'=>[],'affected'=>1];
    if (!preg_match('/^\s*SELECT\s+(PayloadHash,Receipt|SellerLogin,Receipt)\s+FROM\s+dbo\.DMS_Mobile_Orders/i',$sql))
        throw new RuntimeException('This action requires an Azure mobile receipt table and remains on the phone.');
    $saved=backupExistingOrder($db,$GLOBALS['backupRequest']);
    return ['rows'=>$saved?[$saved]:[],'affected'=>0];
}

function backupExistingOrder(AzureBackupPDO $db, array $request): ?array {
    if (array_key_exists('backupExistingReceipt',$GLOBALS)) return $GLOBALS['backupExistingReceipt'];
    $body=$request['body']; $me=$request['me']; $account=$request['account'];
    $mode=(string)$body['mode']; $id=(string)$body['requestId'];
    $metadata=dmsMobileOrderMetadata($db,$me,$body);
    if ($mode==='book') {
        if (empty($metadata['createdAt'])) throw new InvalidArgumentException('Booking creation time is required.');
        $id='2'.dmsMobileDocumentSeller($account,$body).(new DateTimeImmutable($metadata['createdAt']))->setTimezone(new DateTimeZone('Asia/Manila'))->format('ymdHis');
    }
    $scope=[$me['companyId'],$me['siteId'],$id];
    $header=null;
    if ($mode==='bad') {
        $query=$db->prepare('SELECT ITEM_ID,DESCRIPTION,CS,SW,IT,AMOUNT,CONVERT(char(10),DATE_PROCESS,23) DocumentDate FROM dbo.Aquila_Recon_BO WHERE COMPANY_ID=? AND SITE_ID=? AND BO_ID=? AND VAN_ID=? ORDER BY ITEM_ID');
        $query->execute(array_merge($scope,[$me['sellerId']]));$details=$query->fetchAll(PDO::FETCH_ASSOC);
        if (!$details) {$GLOBALS['backupExistingReceipt']=null;return null;}
        $owner=$db->prepare('SELECT TOP(1) USER_PROCESS FROM dbo.Aquila_Stock_Ledger WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=?');
        $owner->execute($scope);
        if (trim((string)$owner->fetchColumn())!==$me['sellerLogin']) throw new InvalidArgumentException('This order belongs to another seller.');
    } else {
        $query=$db->prepare('SELECT CUSTOMER_ID,CUSTOMER_NAME,SELLER_ID,CREATED_BY,INVOICE_TYPE,INVOICE_NUMBER,STATUS,TOTAL_AMOUNT,DISCOUNT,STORE_DISCOUNT,CONVERT(char(10),TRANSACTION_DATE,23) DocumentDate FROM dbo.Aquila_Sales_Order_Transactions WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=?');
        $query->execute($scope);$headers=$query->fetchAll(PDO::FETCH_ASSOC);
        if (!$headers) {$GLOBALS['backupExistingReceipt']=null;return null;}
        if (count($headers)!==1) throw new InvalidArgumentException('Order business ID is ambiguous.');
        $header=$headers[0];
        if (trim((string)$header['CUSTOMER_ID'])!==trim((string)$body['customer']) ||
            trim((string)$header['SELLER_ID'])!==trim((string)$account['SELLER_SUB_ID']) ||
            trim((string)$header['CREATED_BY'])!==$me['sellerLogin'] ||
            !in_array(trim((string)$header['INVOICE_TYPE']),$mode==='book'?['PORTAL','MOBILE']:['MOBILE'],true) ||
            ($mode==='pick' && trim((string)$header['INVOICE_NUMBER'])!==(string)($metadata['invoiceNumber']??$id)))
            throw new InvalidArgumentException('This order ID already belongs to different business data.');
        $query=$db->prepare('SELECT ITEM_ID,DESCRIPTION,BATCH,CS,SW,IT,CS_AMOUNT,SW_AMOUNT,IT_AMOUNT FROM dbo.Aquila_Sales_Order_Details WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=? ORDER BY LINE_ID');
        $query->execute($scope);$details=$query->fetchAll(PDO::FETCH_ASSOC);
    }
    if (($header['DocumentDate']??$details[0]['DocumentDate'])!==mobileTransactionDate($body))
        throw new InvalidArgumentException('This order already exists with a different transaction date.');
    $expected=[];$normalized=[];
    foreach ($body['lines'] as $line) {
        $key=trim((string)$line['sku']).':'.$line['unit'];
        if (isset($expected[$key])) throw new InvalidArgumentException('Duplicate SKU and unit.');
        $expected[$key]=['quantity'=>(int)$line['quantity'],'price'=>round((float)$line['price'],2)];
        $normalized[]=['sku'=>trim((string)$line['sku']),'unit'=>$line['unit'],'quantity'=>(int)$line['quantity'],'price'=>round((float)$line['price'],2)];
    }
    $received=[];$lines=[];$gross=0.0;
    foreach ($details as $row) foreach (['CS','SW','IT'] as $unit) {
        $quantity=(int)$row[$unit];if ($quantity===0)continue;
        $key=trim((string)$row['ITEM_ID']).':'.$unit;
        $amount=(float)($mode==='bad'?$row['AMOUNT']:$row[$unit.'_AMOUNT']);
        if (!isset($expected[$key]) || $quantity<0 || abs(round($quantity*$expected[$key]['price'],2)-$amount)>0.001)
            throw new InvalidArgumentException('This order already exists with different items or prices.');
        $received[$key]=($received[$key]??0)+$quantity;$gross+=$amount;
        $lines[]=['sku'=>trim((string)$row['ITEM_ID']),'description'=>trim((string)$row['DESCRIPTION']),
            'unit'=>$unit,'quantity'=>$quantity,'price'=>$expected[$key]['price'],'batch'=>(string)($row['BATCH']??'')];
    }
    foreach ($expected as $key=>$line) if (($received[$key]??0)!==$line['quantity'])
        throw new InvalidArgumentException('This order already exists with different quantities.');
    usort($normalized,static function($a,$b){return strcmp($a['sku'].':'.$a['unit'],$b['sku'].':'.$b['unit']);});
    $identity=[trim((string)$body['customer']),$mode,!empty($body['isDeviate']),$normalized];if($metadata)$identity[]=$metadata;
    $company=$db->prepare('SELECT NAME FROM dbo.Aquila_COMPANY WHERE ID=?');$company->execute([$me['companyId']]);
    $total=$header?(float)$header['TOTAL_AMOUNT']:$gross;
    $storeDiscount=$header?(float)$header['DISCOUNT']:0;
    $receipt=array_merge(['id'=>$body['requestId'],'orderId'=>$id,'mode'=>$mode,'customer'=>trim((string)$body['customer']),
        'customerName'=>$header['CUSTOMER_NAME']??'','date'=>mobileTransactionDate($body),'companyName'=>(string)$company->fetchColumn(),
        'total'=>round($total,2),'subtotal'=>round($gross,2),'discount'=>round($gross-$total,2),'customerDiscount'=>$storeDiscount,
        'customerDiscountRate'=>$header?(float)$header['STORE_DISCOUNT']:0,'schemeDiscount'=>round($gross-$total-$storeDiscount,2),
        'isDeviate'=>!empty($body['isDeviate']),'lines'=>$lines,'recoveredFromBusinessTables'=>true],$metadata);
    $saved=['PayloadHash'=>hash('sha256',json_encode($identity)),'SellerLogin'=>$me['sellerLogin'],'Receipt'=>json_encode($receipt)];
    $GLOBALS['backupExistingReceipt']=$saved;return $saved;
}
