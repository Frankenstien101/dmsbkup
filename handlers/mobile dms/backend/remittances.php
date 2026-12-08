<?php
declare(strict_types=1);
require_once __DIR__.'/../../DB/seller_code.php';
require_once __DIR__ . '/transaction_date.php';

function dmsMobileRemittanceList(PDO $db, array $me, string $seller): array {
    $q = $db->prepare('SELECT LINE_ID,REMITTANCE_ID,PAYMENT_ID,DATE_PAYMENT,PAYMENT_TYPE,ACCOUNT_ID,AMOUNT,STATUS,OUTLET FROM dbo.Aquila_Remittances WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND SELLER_ID=? ORDER BY DATE_PAYMENT DESC,LINE_ID DESC');
    $q->execute([$me['companyId'],$me['siteId'],$me['sellerId'],$seller]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function dmsMobileRemittanceAmount($value): int {
    if (!is_string($value) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $value)) {
        throw new InvalidArgumentException('Enter cash and cheque amounts with no more than two decimal places.');
    }
    $parts = explode('.', $value);
    return (int)$parts[0] * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
}

function dmsMobileSaveRemittance(PDO $db, array $me, array $account, array $body): array {
    $seller = trim((string)$account['SELLER_SUB_ID']);
    $request = (string)($body['requestId'] ?? '');
    if ($seller === '' || !preg_match('/^[A-Za-z0-9-]{16,100}$/D', $request)) throw new InvalidArgumentException('Reopen Add Remittance and try again.');
    $cash = dmsMobileRemittanceAmount($body['cash'] ?? '0');
    $cheque = dmsMobileRemittanceAmount($body['cheque'] ?? '0');
    if ($cash + $cheque <= 0) throw new InvalidArgumentException('Enter a cash or cheque amount greater than zero.');
    $outlet = trim((string)($body['outlet'] ?? ''));
    $outlets = ['Office','PNB','Palawan','Gcash','Paymaya','RCBC','Others'];
    if (!in_array($outlet, $outlets, true)) throw new InvalidArgumentException('Select an outlet.');
    if ($outlet === 'Others') {
        $outlet = trim((string)($body['otherOutlet'] ?? ''));
        if ($outlet === '') throw new InvalidArgumentException('Enter the outlet name.');
    }
    $number = trim((string)($body['reference'] ?? $body['chequeNumber'] ?? ''));
    if (strlen($outlet) > 200 || strlen($number) > 200) throw new InvalidArgumentException('Outlet and reference must not exceed 200 bytes.');
    $date = mobileTransactionDate($body);
    $scope = [$me['companyId'],$me['siteId'],$me['sellerId'],$seller];
    $namedId = trim((string)($body['remittanceId'] ?? ''));
    if ($namedId !== '') {
        $createdAt = (string)($body['createdAt'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $createdAt) || empty($account['LINEID'])) {
            throw new InvalidArgumentException('Remittance requires the seller LINEID and creation time.');
        }
        $expected = 'RMT' . dmsMobileDocumentSeller($account,$body) . (new DateTimeImmutable($createdAt))->setTimezone(new DateTimeZone('Asia/Manila'))->format('YmdHis');
        if (!hash_equals($expected, $namedId) || $request !== $namedId) throw new InvalidArgumentException('Remittance ID does not match your seller identity and creation time.');
    }
    $prefix = $namedId !== '' ? $namedId : 'MR-'.substr(hash('sha256',json_encode([$scope,$request])),0,40);
    $lines = [];
    foreach (['CASH'=>$cash,'CHEQUE'=>$cheque] as $type=>$cents) {
        if ($cents > 0) $lines[] = ['id'=>$prefix.'-'.$type,'type'=>$type,'amount'=>number_format($cents / 100,2,'.',''),'account'=>isset($body['reference']) || $type==='CHEQUE'?$number:''];
    }
    $owns = !$db->inTransaction();
    if ($owns) $db->beginTransaction();
    try {
        // Serialize retries and new submissions for the same van, including header creation.
        $lock = $db->prepare("DECLARE @result int; EXEC @result=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=10000; SELECT @result");
        $lock->execute(['mobile-remittance-'.hash('sha256',json_encode(array_slice($scope,0,3)))]);
        $result = (int)$lock->fetchColumn(); $lock->closeCursor();
        if ($result < 0) throw new InvalidArgumentException('Another remittance is saving. Please retry.');
        $q = $db->prepare('SELECT PAYMENT_ID,PAYMENT_TYPE,AMOUNT,ACCOUNT_ID,OUTLET,REMITTANCE_ID FROM dbo.Aquila_Remittances WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND SELLER_ID=? AND PAYMENT_ID IN (?,?)');
        $q->execute(array_merge($scope,[$prefix.'-CASH',$prefix.'-CHEQUE']));
        $existing = $q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
        if ($existing) {
            if (count($existing) !== count($lines)) throw new InvalidArgumentException('This submission was already saved with different amounts. Refresh the list.');
            foreach ($existing as $row) {
                $matches = array_values(array_filter($lines, static function(array $line) use ($row): bool { return $line['id'] === $row['PAYMENT_ID']; }));
                if (count($matches)!==1 || number_format((float)$row['AMOUNT'],2,'.','')!==$matches[0]['amount'] || trim((string)$row['ACCOUNT_ID'])!==$matches[0]['account'] || (string)$row['OUTLET']!==$outlet) throw new InvalidArgumentException('This submission was already saved with different details. Refresh the list.');
            }
            if ($owns) $db->commit();
            return ['id'=>$existing[0]['REMITTANCE_ID'],'duplicate'=>true];
        }
        $q = $db->prepare("SELECT TOP 1 RECON_ID FROM dbo.Aquila_Recon_Transaction r WITH(HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND STATUS='RECONCILED' AND DATE_FROM<=? AND DATE_TO>=? AND NOT (DATE_TO=CAST(? AS date) AND EXISTS(SELECT 1 FROM dbo.Aquila_Recon_Transaction p WHERE p.COMPANY_ID=r.COMPANY_ID AND p.SITE_ID=r.SITE_ID AND p.VAN_ID=r.VAN_ID AND p.STATUS='PENDING' AND p.DATE_FROM=r.DATE_TO AND p.DATE_TO>r.DATE_TO))");
        $q->execute([$me['companyId'],$me['siteId'],$me['sellerId'],$date,$date,$date]);
        $closed = $q->fetchColumn(); $q->closeCursor();
        if ($closed !== false) throw new InvalidArgumentException('Today belongs to a reconciled period. Finance must reopen it before adding remittance.');
        $headers = [];
        if ($namedId === '') {
            // Keep older queued remittances compatible with their original period header.
            $q = $db->prepare("SELECT LINE_ID,REMITTANCE_ID FROM dbo.Aquila_Remittances_Transaction WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND STATUS='ACTIVE' AND DATE_FROM<=? AND DATE_TO>=?");
            $q->execute([$me['companyId'],$me['siteId'],$me['sellerId'],$date,$date]);
            $headers = $q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
            $headers = array_values(array_filter($headers, static function (array $header): bool {
                return !preg_match('/^RMT\d{15,24}$/D', (string)$header['REMITTANCE_ID']);
            }));
        } else {
            $q = $db->prepare('SELECT REMITTANCE_ID FROM dbo.Aquila_Remittances_Transaction WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND REMITTANCE_ID=?');
            $q->execute([$me['companyId'],$me['siteId'],$namedId]);
            $collision = $q->fetchColumn(); $q->closeCursor();
            if ($collision !== false) throw new InvalidArgumentException('This remittance ID already exists. Reopen Add Remittance.');
        }
        if (count($headers)>1) throw new InvalidArgumentException('Multiple active remittance periods cover today. Finance must resolve them first.');
        $id = $namedId !== '' ? $namedId : ($headers ? $headers[0]['REMITTANCE_ID'] : 'RMT-M-'.bin2hex(random_bytes(12)));
        if (!$headers) {
            $q = $db->prepare("INSERT INTO dbo.Aquila_Remittances_Transaction(COMPANY_ID,SITE_ID,REMITTANCE_ID,DATE_FROM,DATE_TO,TOTAL_AMOUNT,STATUS,VAN_ID,DATE_CREATED,CREATED_BY,SELLER_ID) VALUES(?,?,?,?,?,0,'ACTIVE',?,GETDATE(),?,?)");
            $q->execute([$me['companyId'],$me['siteId'],$id,$date,$date,$me['sellerId'],$me['sellerLogin'],$seller]); $q->closeCursor();
        }
        $q = $db->prepare("INSERT INTO dbo.Aquila_Remittances(COMPANY_ID,SITE_ID,REMITTANCE_ID,PAYMENT_ID,VAN_ID,SELLER_ID,DATE_PAYMENT,PAYMENT_TYPE,ACCOUNT_ID,AMOUNT,STATUS,DATE_PROCESS,PROCESS_BY,RECON_ID,OUTLET) VALUES(?,?,?,?,?,?,?,?,?,?,'PROCESS',GETDATE(),?,'0',?)");
        foreach ($lines as $line) {
            $q->execute([$me['companyId'],$me['siteId'],$id,$line['id'],$me['sellerId'],$seller,$date,$line['type'],$line['account'],$line['amount'],$me['sellerLogin'],$outlet]); $q->closeCursor();
        }
        $q = $db->prepare("UPDATE dbo.Aquila_Remittances_Transaction SET TOTAL_AMOUNT=(SELECT COALESCE(SUM(AMOUNT),0) FROM dbo.Aquila_Remittances WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND REMITTANCE_ID=? AND STATUS IN ('PROCESS','PROCESSED')) WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=? AND REMITTANCE_ID=?");
        $key = [$me['companyId'],$me['siteId'],$me['sellerId'],$id];
        $q->execute(array_merge($key,$key)); $q->closeCursor();
        if ($owns) $db->commit();
        return ['id'=>$id,'duplicate'=>false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        throw $error;
    }
}
