<?php
declare(strict_types=1);
require_once __DIR__ . '/transaction_date.php';
require_once __DIR__ . '/store_images.php';

function mobileStoreOptions(PDO $db, array $me): array
{
    $query = $db->prepare("SELECT DISTINCT LTRIM(RTRIM(ch.CHANNEL)) AS channel, LTRIM(RTRIM(COALESCE(ch.SUB_CHANNEL,''))) AS subChannel FROM dbo.Aquila_Customer_Channel ch WHERE ch.COMPANY_ID=? AND ch.ACTIVE='ACTIVE' AND NULLIF(LTRIM(RTRIM(ch.CHANNEL)),'') IS NOT NULL AND LEN(LTRIM(RTRIM(ch.CHANNEL)))<=50 AND LEN(LTRIM(RTRIM(COALESCE(ch.SUB_CHANNEL,''))))<=50 AND EXISTS(SELECT 1 FROM dbo.Aquila_Customers c WHERE c.COMPANY_ID=ch.COMPANY_ID AND c.SITE_ID=? AND c.STORE_CODE=ch.CUSTOMER_ID) ORDER BY channel,subChannel");
    $query->execute([$me['companyId'],$me['siteId']]);
    $rows = $query->fetchAll(PDO::FETCH_ASSOC); $query->closeCursor();
    return ['channels'=>$rows];
}

function mobileStorePhoto(array $me, string $id, $photo, int $slot, bool $requireGps=true, bool $requireAccuracy=true): ?array
{
    if ($photo === null) return null;
    if (!is_array($photo) || !isset($photo['base64']) || !is_string($photo['base64']) || strlen($photo['base64']) > 2800000) {
        throw new InvalidArgumentException('Invalid store photo. Retake the photo.');
    }
    $bytes = base64_decode($photo['base64'], true);
    $size = $bytes === false ? false : @getimagesizefromstring($bytes);
    if (!$size || $size[2] !== IMAGETYPE_JPEG || min($size[0], $size[1]) < 240 || max($size[0], $size[1]) > 1600) {
        throw new InvalidArgumentException('Store photos must be valid camera JPEG images.');
    }
    foreach (($requireGps || isset($photo['latitude']) || isset($photo['longitude'])) ? ['latitude' => 90, 'longitude' => 180] : [] as $field => $limit) {
        if (!isset($photo[$field]) || !is_numeric($photo[$field]) || !is_finite((float)$photo[$field]) || abs((float)$photo[$field]) > $limit) {
            throw new InvalidArgumentException('A store photo must include its captured GPS location.');
        }
    }
    if ($requireGps && $requireAccuracy && (!isset($photo['accuracy']) || !is_numeric($photo['accuracy']) || !is_finite((float)$photo['accuracy']) || (float)$photo['accuracy']<0 || (float)$photo['accuracy']>50)) {
        throw new InvalidArgumentException('Invalid photo GPS accuracy.');
    }
    if (empty($photo['capturedAt']) || strtotime((string)$photo['capturedAt']) === false) {
        throw new InvalidArgumentException('Invalid photo GPS capture details.');
    }
    $key = hash('sha256', json_encode([$me['companyId'], $me['siteId'], $id, $slot, hash('sha256', $bytes)]));
    return ['path' => 'mobile dms/store-images/' . $key . '.jpg', 'bytes' => mobileImageJpeg($bytes,960,80)];
}

function mobileSaveStorePhoto(array $image, array &$createdFiles): void
{
    $directory = dirname(__DIR__) . '/store-images';
    if (!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('Unable to create the store image folder.');
    $file = $directory . '/' . basename($image['path']);
    if (is_file($file)) return;
    $temporary = tempnam($directory,'photo-');
    if ($temporary===false) throw new RuntimeException('Store photo folder is not writable.');
    try {
        if (file_put_contents($temporary,$image['bytes'],LOCK_EX)!==strlen($image['bytes']) || !rename($temporary,$file)) throw new RuntimeException('Unable to save the store photo.');
        $createdFiles[] = $file;
    } finally { if (is_file($temporary)) unlink($temporary); }
}

function mobileUpdateStorePhoto(PDO $db, array $me, array $account, array $body): array
{
    $id = (string)($body['requestId'] ?? '');
    $customer = trim((string)($body['customer'] ?? ''));
    $slot = (int)($body['slot'] ?? 0);
    if (!preg_match('/^SP-[A-Za-z0-9-]{16,80}$/D',$id) || $customer==='' || !in_array($slot,[1,2],true)) throw new InvalidArgumentException('Select a store photo to replace.');
    $image = mobileStorePhoto($me,$id,$body['photo'] ?? null,$slot,true,false);
    if ($image===null) throw new InvalidArgumentException('Take a new store photo before saving.');
    $hash = hash('sha256',json_encode([$customer,$slot,$body['photo']]));
    $owns = !$db->inTransaction();
    $createdFiles = [];
    if ($owns) $db->beginTransaction();
    try {
        $query = $db->prepare('SELECT SellerLogin,PayloadHash FROM dbo.DMS_Mobile_Store_Photos WITH(UPDLOCK,HOLDLOCK) WHERE CompanyId=? AND SiteId=? AND RequestId=?');
        $query->execute([$me['companyId'],$me['siteId'],$id]);
        $saved = $query->fetch(PDO::FETCH_ASSOC); $query->closeCursor();
        if ($saved) {
            if (!hash_equals((string)$saved['SellerLogin'],(string)$me['sellerLogin']) || !hash_equals((string)$saved['PayloadHash'],$hash)) throw new InvalidArgumentException('This photo request was already saved with different details.');
            if ($owns) $db->commit();
            return ['id'=>$id,'duplicate'=>true];
        }
        $query = $db->prepare("SELECT c.STORE_CODE FROM dbo.Aquila_Customers c WITH(UPDLOCK,HOLDLOCK) WHERE c.COMPANY_ID=? AND c.SITE_ID=? AND c.STORE_CODE=? AND EXISTS(SELECT 1 FROM dbo.Aquila_Coverage v WHERE v.COMPANY_ID=c.COMPANY_ID AND v.SITE_ID=c.SITE_ID AND v.CUSTOMER_ID=c.STORE_CODE AND v.SELLER_ID=? AND v.STATUS='ACTIVE')");
        $query->execute([$me['companyId'],$me['siteId'],$customer,trim((string)$account['SELLER_SUB_ID'])]);
        $matches = $query->fetchAll(PDO::FETCH_COLUMN); $query->closeCursor();
        if (count($matches)!==1) throw new InvalidArgumentException('This store is not assigned to your seller account.');
        mobileSaveStorePhoto($image,$createdFiles);
        $column = $slot===1 ? 'IMAGE1' : 'IMAGE2';
        $query = $db->prepare("UPDATE dbo.Aquila_Customers SET [$column]=? WHERE COMPANY_ID=? AND SITE_ID=? AND STORE_CODE=?");
        $query->execute([$image['path'],$me['companyId'],$me['siteId'],$customer]); $query->closeCursor();
        $photo = $body['photo'];
        $query = $db->prepare('INSERT INTO dbo.DMS_Mobile_Store_Photos(CompanyId,SiteId,RequestId,SellerLogin,PayloadHash,CustomerId,ImageSlot,ImagePath,CapturedLatitude,CapturedLongitude,CapturedAt) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
        $query->execute([$me['companyId'],$me['siteId'],$id,$me['sellerLogin'],$hash,$customer,$slot,$image['path'],$photo['latitude'],$photo['longitude'],$photo['capturedAt']]); $query->closeCursor();
        if ($owns) $db->commit();
        return ['id'=>$id,'duplicate'=>false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        foreach ($createdFiles as $file) { if (is_file($file)) unlink($file); }
        throw $error;
    }
}

function mobileCreateStore(PDO $db, array $me, array $account, array $body): array
{
    $id = (string) ($body['requestId'] ?? '');
    $name = trim((string) ($body['name'] ?? ''));
    $address = trim((string) ($body['address'] ?? ''));
    $phone = trim((string) ($body['phone'] ?? ''));
    $frequency = trim((string)($body['frequency'] ?? ''));
    $poDay = strtoupper(trim((string)($body['poDay'] ?? '')));
    $channel = trim((string)($body['channel'] ?? ''));
    $subChannel = trim((string)($body['subChannel'] ?? ''));
    // Previously queued enrollments without these fields remain uploadable.
    $hasSelections = (bool)array_intersect(['frequency','poDay','channel','subChannel'],array_keys($body));
    if ($hasSelections && (!in_array($frequency,['F1','F2','F3','F4'],true) ||
        !in_array($poDay,['MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY','SATURDAY','SUNDAY'],true) ||
        $channel==='' || strlen($channel)>50 || strlen($subChannel)>50 || !array_key_exists('subChannel',$body))) {
        throw new InvalidArgumentException('Select Frequency, PO day, Channel and Sub-channel.');
    }
    if (!preg_match('/^MS-[A-Za-z0-9-]{16,80}$/D', $id) || $name === '' || $address === '' ||
        strlen($name) > 150 || strlen($address) > 500 || strlen($phone) > 500) {
        throw new InvalidArgumentException('Enter a store name and address within the allowed length.');
    }
    $latitude = $body['latitude'] ?? null;
    $longitude = $body['longitude'] ?? null;
    if (($latitude === null) !== ($longitude === null) ||
        ($latitude !== null && (!is_numeric($latitude) || !is_numeric($longitude) ||
        abs((float) $latitude) > 90 || abs((float) $longitude) > 180))) {
        throw new InvalidArgumentException('Invalid store location.');
    }
    $seller = trim((string) $account['SELLER_SUB_ID']);
    if ($seller === '') throw new InvalidArgumentException('Seller identity is missing.');
    $image1 = mobileStorePhoto($me, $id, $body['image1'] ?? null, 1, true, false);
    $image2 = mobileStorePhoto($me, $id, $body['image2'] ?? null, 2, true, false);
    $firstPhoto = $body['image1'] ?? $body['image2'] ?? null;
    if ($firstPhoto !== null) {
        $latitude = (float)$firstPhoto['latitude'];
        $longitude = (float)$firstPhoto['longitude'];
    }
    $createdFiles = [];
    $owns = !$db->inTransaction();
    if ($owns) $db->beginTransaction();
    try {
        // PROCESS_ID survives approval when the temporary store code is replaced.
        $query = $db->prepare('SELECT STORE_CODE,CUSTOMER_NAME,ADDRESS,PHONE_NUMBER,ADDED_BY,LATITUDE,LONGITUDE,IMAGE1,IMAGE2,FREQUENCY,DAY_OF_WEEK,STORE_CHANNEL,STORE_SUB_CHANNEL FROM dbo.Aquila_Customers_Temp WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND PROCESS_ID=?');
        $query->execute([$me['companyId'], $me['siteId'], $id]);
        $saved = $query->fetchAll(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($saved) {
            if (count($saved) !== 1 || [(string)$saved[0]['CUSTOMER_NAME'], (string)$saved[0]['ADDRESS'],
                (string)$saved[0]['PHONE_NUMBER'], (string)$saved[0]['ADDED_BY']] !== [$name, $address, $phone, $seller] ||
                ($saved[0]['LATITUDE'] === null ? null : (float)$saved[0]['LATITUDE']) !== ($latitude === null ? null : (float)$latitude) ||
                ($saved[0]['LONGITUDE'] === null ? null : (float)$saved[0]['LONGITUDE']) !== ($longitude === null ? null : (float)$longitude) ||
                (string)$saved[0]['IMAGE1'] !== (string)($image1['path'] ?? '') ||
                (string)$saved[0]['IMAGE2'] !== (string)($image2['path'] ?? '') ||
                [(string)$saved[0]['FREQUENCY'],(string)$saved[0]['DAY_OF_WEEK'],(string)$saved[0]['STORE_CHANNEL'],(string)$saved[0]['STORE_SUB_CHANNEL']] !== [$frequency,$poDay,$channel,$subChannel]) {
                throw new InvalidArgumentException('This store request was already saved with different details.');
            }
        } else {
            if ($hasSelections) {
                $validPair = false;
                foreach (mobileStoreOptions($db,$me)['channels'] as $pair) {
                    if ($pair['channel']===$channel && $pair['subChannel']===$subChannel) { $validPair=true; break; }
                }
                if (!$validPair) throw new InvalidArgumentException('Channel and Sub-channel are not configured for this company and site. Sync the options and select again.');
            }
            foreach ([$image1,$image2] as $image) {
                if ($image!==null) mobileSaveStorePhoto($image,$createdFiles);
            }
            $query = $db->prepare("INSERT INTO dbo.Aquila_Customers_Temp(COMPANY_ID,SITE_ID,STORE_CODE,CUSTOMER_NAME,ADDRESS,PHONE_NUMBER,LATITUDE,LONGITUDE,PROCESS_ID,STATUS,ADDED_BY,DSP_CODE,DATE_ENROLLED,IMAGE1,IMAGE2,FREQUENCY,DAY_OF_WEEK,STORE_CHANNEL,STORE_SUB_CHANNEL) VALUES(?,?,?,?,?,?,?,?,?,'NEW',?,?,?,?,?,?,?,?,?)");
            $query->execute([$me['companyId'], $me['siteId'], $id, $name, $address, $phone,
                $latitude, $longitude, $id, $seller, $me['sellerId'], mobileTransactionDate($body),
                $image1['path'] ?? null, $image2['path'] ?? null,
                $frequency ?: null,$poDay ?: null,$channel ?: null,$subChannel]);
            $query->closeCursor();
        }
        if ($owns) $db->commit();
        return ['id' => $id, 'pendingApproval' => true, 'duplicate' => (bool) $saved];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        foreach ($createdFiles as $file) { if (is_file($file)) unlink($file); }
        throw $error;
    }
}
