<?php
// Local mobile identity. The counter never reuses codes after a seller is removed.
function dmsInstallSellerCodes(PDO $db): void
{
    if (!$db->inTransaction()) throw new RuntimeException('Seller code installation requires a transaction.');
    $batches=preg_split('/^GO\s*$/mi',file_get_contents(__DIR__.'/../sql/20261201_seller_code.sql'));
    foreach ($batches as $sql) if (trim($sql)!=='') $db->exec($sql);
}

function dmsSellerCode(array $account): string
{
    $code=trim((string)($account['seller_code']??''));
    if (!preg_match('/^[0-9]{4}$/D',$code) || $code==='0000') throw new InvalidArgumentException('Seller code is unavailable. Sync your account before creating a transaction.');
    return $code;
}

function dmsMobileDocumentSeller(array $account,array $body): string
{
    // Old offline payloads retain their original identity when they are uploaded.
    if (!array_key_exists('sellerCode',$body)) {
        $legacy=(string)($account['LINEID']??'');
        if (!preg_match('/^[1-9][0-9]*$/D',$legacy)) throw new InvalidArgumentException('The queued transaction seller identity is unavailable.');
        return $legacy;
    }
    $code=dmsSellerCode($account);
    if (!hash_equals($code,(string)$body['sellerCode'])) throw new InvalidArgumentException('Transaction seller code does not match the signed-in seller.');
    return $code;
}
