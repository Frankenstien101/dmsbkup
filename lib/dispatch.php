<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Manila');
ini_set('display_errors','0');
require '/app/bridge.php';
require '/app/orders-compat.php';
$request=json_decode(file_get_contents('/request.json'),true);
$GLOBALS['backupRequest']=$request;
$GLOBALS['backupHasReceiptTable']=$request['hasReceiptTable'];
$db=new AzureBackupPDO();$me=$request['me'];$account=$request['account'];$body=$request['body'];
try {
    switch ($request['action']) {
        case 'order':
            require '/app/mobile dms/backend/orders.php';
            $result=['receipt'=>dmsMobileCompleteOrder($db,$me,$account,$body)];break;
        case 'booking-cancel':
            require '/app/mobile dms/backend/orders.php';
            $result=['cancelled'=>dmsMobileCancelUnsentBooking($db,$me,$body)];break;
        case 'remittance-save':
            require '/app/mobile dms/backend/remittances.php';
            $result=['saved'=>dmsMobileSaveRemittance($db,$me,$account,$body)];break;
        case 'van-lock':case 'van-accept':case 'van-reject':case 'van-unload':case 'van-proposal-save':
            require '/app/mobile dms/backend/van.php';
            if($request['action']==='van-unload')$saved=mobileVanUnload($db,$me,$body);
            elseif($request['action']==='van-proposal-save')$saved=mobileVanSaveProposal($db,$me,$body);
            else $saved=mobileVanAccept($db,$me,(string)($body['id']??''),['van-lock'=>'lock','van-accept'=>'accept','van-reject'=>'reject'][$request['action']]);
            $result=['saved'=>$saved];break;
        case 'store-create':
            require '/app/mobile dms/backend/stores.php';
            $result=['saved'=>mobileCreateStore($db,$me,$account,$body)];break;
        case 'store-relocate':
            require '/app/mobile dms/backend/relocations.php';
            $result=['saved'=>mobileStoreRelocation($db,$me,$account,$body)];break;
        case 'store-request-save':case 'store-request-cancel':
            require '/app/mobile dms/backend/store_requests.php';
            $result=['saved'=>mobileSaveStoreRequest($db,$me,$body,$request['action']==='store-request-cancel')];break;
        default:throw new InvalidArgumentException('This operation stays on the local server.');
    }
    echo json_encode(array_merge(['ok'=>true,'databaseSource'=>'azure'], $result),JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    if($db->inTransaction())$db->rollBack();
    echo json_encode(['ok'=>false,'status'=>$error instanceof InvalidArgumentException?422:503,'message'=>$error->getMessage()]);
}
