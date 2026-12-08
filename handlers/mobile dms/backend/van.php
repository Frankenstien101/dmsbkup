<?php
declare(strict_types=1);
require_once __DIR__ . '/transaction_date.php';

function mobileVanRows(PDO $db, string $sql, array $values = []): array
{
    $q = $db->prepare($sql);
    $q->execute($values);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $q->closeCursor();
    return $rows;
}
function mobileVanScope(array $me): array
{
    return [$me["companyId"], $me["siteId"], $me["sellerId"]];
}
function mobileVanInventory(PDO $db, array $me): array
{
    $owns = !$db->inTransaction();
    if ($owns) { $db->exec('SET TRANSACTION ISOLATION LEVEL SNAPSHOT'); $db->beginTransaction(); }
    try {
        $items = mobileVanRows($db, 'SELECT LINE_ID,SELLER_ID,ITEM_ID,DESCRIPTION,BATCH,CS,SW,IT,SIH_IT,ITEM_PER_CASE,ITEM_PER_SW FROM dbo.Aquila_Van_Inventory WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? ORDER BY DESCRIPTION,ITEM_ID,BATCH,LINE_ID', mobileVanScope($me));
        $applied = mobileVanRows($db, "SELECT RequestId FROM dbo.DMS_Mobile_Orders WHERE CompanyId=? AND SiteId=? AND SellerLogin=? AND Mode IN('pick','bad')", [$me['companyId'], $me['siteId'], $me['sellerLogin']]);
        if ($owns) $db->commit();
        return ['source'=>'Aquila_Van_Inventory', 'van'=>trim((string) $me['sellerId']), 'items'=>$items, 'appliedOrderIds'=>array_column($applied, 'RequestId')];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) $db->rollBack();
        throw $error;
    } finally { if ($owns) $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED'); }
}
function mobileInventoryPercentage(float $beginning, float $loadings, float $sales): array
{
    $available = round($beginning + $loadings, 2);
    $remaining = round($available - $sales, 2);
    return ['basis'=>'remaining-percentage', 'value'=>$available != 0 ? $remaining / $available * 100 : null,
        'beginning'=>$beginning, 'loadings'=>$loadings, 'sales'=>$sales, 'remaining'=>$remaining];
}
function mobileVanInventoryFactor(PDO $db, array $me, string $date): ?array
{
    // Match the finalized Van Recon report: use its recorded balances and van scope.
    $rows = mobileVanRows($db, "SELECT TOP(1) RECON_ID,DATE_FROM,DATE_TO,BEGINNING,LOADINGS
        FROM dbo.Aquila_Recon_Transaction WHERE COMPANY_ID=? AND SITE_ID=? AND VAN_ID=?
        AND STATUS='RECONCILED' AND DATE_TO<=? ORDER BY DATE_TO DESC,DATE_PROCESSED DESC,RECON_ID DESC",
        array_merge(mobileVanScope($me), [$date]));
    if (!$rows) return null;
    $row = $rows[0];
    // Same invoiced MOBILE sales and parent-van/sub-ID attribution as Van Recon.
    $sales = mobileVanRows($db, "SELECT COALESCE(SUM(H.TOTAL_AMOUNT),0) AMOUNT FROM dbo.Aquila_Sales_Order_Transactions H
        WHERE H.COMPANY_ID=? AND H.SITE_ID=? AND H.STATUS='INVOICED' AND H.INVOICE_TYPE='MOBILE'
        AND H.TRANSACTION_DATE>=? AND H.TRANSACTION_DATE<DATEADD(day,1,CAST(? AS date))
        AND (H.SELLER_ID=? OR EXISTS(SELECT 1 FROM dbo.Aquila_Seller S WHERE S.COMPANY_ID=H.COMPANY_ID
            AND S.SITE_ID=H.SITE_ID AND S.SELLER_ID=? AND S.SELLER_SUB_ID=H.SELLER_ID))",
        [$me['companyId'], $me['siteId'], $row['DATE_FROM'], $row['DATE_TO'], $me['sellerId'], $me['sellerId']]);
    return array_merge(mobileInventoryPercentage((float) $row['BEGINNING'], (float) $row['LOADINGS'], (float) $sales[0]['AMOUNT']),
        ['reconId'=>$row['RECON_ID'], 'from'=>$row['DATE_FROM'], 'to'=>$row['DATE_TO']]);
}
function mobileVanHeader(
    PDO $db,
    array $me,
    string $id,
    bool $lock = false
): array {
    $rows = mobileVanRows(
        $db,
        "SELECT * FROM dbo.Aquila_Van_Loading_Transaction" .
            ($lock ? " WITH(UPDLOCK,HOLDLOCK)" : "") .
            " WHERE LOADING_ID=?",
        [$id]
    );
    if (count($rows) !== 1) {
        throw new InvalidArgumentException(
            "Loading was not found or its ID is ambiguous."
        );
    }
    $row = $rows[0];
    if (
        [
            (string) $row["COMPANY_ID"],
            (string) $row["SITE_ID"],
            (string) $row["SELLER_ID"]
        ] !== array_map("strval", mobileVanScope($me))
    ) {
        throw new InvalidArgumentException(
            "This loading does not belong to your van."
        );
    }
    return $row;
}
function mobileVanDetails(PDO $db, array $me, string $id): array
{
    mobileVanHeader($db, $me, $id);
    return mobileVanRows(
        $db,
        "SELECT LINE_ID,SELLER_ID,ITEM_CODE,DESCRIPTION,BATCH,CS,SW,IT,PRICE,ITEM_PER_CASE,ITEM_PER_SW FROM dbo.Aquila_Van_Loading_Details WHERE TRANSACTION_ID=? ORDER BY LINE_ID",
        [$id]
    );
}
function mobileVanLockInfo(array $header, array $me, array $sellers): array
{
    $saved = trim((string) $header['LOCKED_BY']);
    $matches = [];
    foreach ($sellers as $seller) {
        if ($saved !== '' && trim((string) $seller['SELLER_SUB_ID']) === $saved) $matches[] = $seller;
    }
    // Resolve older login-based locks only when they identify one sub-ID.
    if (!$matches && $saved !== '') {
        $login = strpos($saved, 'MOBILE:') === 0 ? substr($saved, 7) : $saved;
        foreach ($sellers as $seller) {
            if (trim((string) $seller['SELLER_LOGIN']) === $login) $matches[] = $seller;
        }
    }
    $owner = count($matches) === 1 ? $matches[0] : null;
    $subId = $owner ? trim((string) $owner['SELLER_SUB_ID']) : '';
    $currentSubId = trim((string) ($me['sellerSubId'] ?? ''));
    return [
        'LOCKED_BY_SUB_ID' => $subId,
        'LOCKED_BY_NAME' => $owner ? trim((string) $owner['SELLER_NAME']) : $saved,
        'CAN_RESPOND' => $subId !== '' && $currentSubId !== '' && $subId === $currentSubId
    ];
}
function mobileVanSellers(PDO $db, array $me): array
{
    return mobileVanRows($db, 'SELECT SELLER_SUB_ID,SELLER_LOGIN,SELLER_NAME FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=?', mobileVanScope($me));
}
function mobileVanLoads(PDO $db, array $me): array
{
    $rows = mobileVanRows($db, "SELECT H.LOADING_ID,H.DATE_CREATED,H.AMOUNT,H.TOTAL_LINES,H.STATUS,H.LOCKED_BY,
        COALESCE(Q.TOTAL_CS,0) TOTAL_CS,COALESCE(Q.TOTAL_SW,0) TOTAL_SW,COALESCE(Q.TOTAL_IT,0) TOTAL_IT
        FROM dbo.Aquila_Van_Loading_Transaction H
        OUTER APPLY (SELECT SUM(CS) TOTAL_CS,SUM(SW) TOTAL_SW,SUM(IT) TOTAL_IT
            FROM dbo.Aquila_Van_Loading_Details WHERE TRANSACTION_ID=H.LOADING_ID) Q
        WHERE H.COMPANY_ID=? AND H.SITE_ID=? AND H.SELLER_ID=?
        AND H.STATUS IN('ALLOCATED','LOCKED','APPROVED','REJECTED')
        ORDER BY H.DATE_CREATED DESC,H.LINEID DESC", mobileVanScope($me));
    $sellers = mobileVanSellers($db, $me);
    foreach ($rows as &$row) $row = array_merge($row, mobileVanLockInfo($row, $me, $sellers));
    unset($row);
    return $rows;
}
function mobileVanAccept(PDO $db, array $me, string $id, string $action): array
{
    if ($id === "" || !in_array($action, ["lock", "accept", "reject"], true)) {
        throw new InvalidArgumentException("Select a loading transaction.");
    }
    $owns = !$db->inTransaction();
    if ($owns) {
        $db->beginTransaction();
    }
    try {
        $header = mobileVanHeader($db, $me, $id, true);
        $owner = trim((string) ($me['sellerSubId'] ?? ''));
        if ($owner === '') throw new InvalidArgumentException('Your seller sub-ID is missing. Sign in again.');
        $lockInfo = mobileVanLockInfo($header, $me, mobileVanSellers($db, $me));
        $ownsLock = $lockInfo['CAN_RESPOND'];
        $lockedMessage = 'Loading is locked by ' . ($lockInfo['LOCKED_BY_NAME'] ?: 'another seller') .
            ($lockInfo['LOCKED_BY_SUB_ID'] !== '' ? ' (' . $lockInfo['LOCKED_BY_SUB_ID'] . ')' : '') .
            '. Only that seller sub-ID can accept or reject it.';
        if ($header['STATUS'] !== 'ALLOCATED' && !$ownsLock) throw new InvalidArgumentException($lockedMessage);
        if ($action === "reject") {
            if ($header['STATUS'] === 'REJECTED') {
                if ($owns) $db->commit();
                return ['status'=>'REJECTED', 'duplicate'=>true];
            }
            if ($header['STATUS'] !== 'LOCKED' || !$ownsLock) {
                throw new InvalidArgumentException('Lock this loading before rejecting it.');
            }
            $q = $db->prepare("UPDATE dbo.Aquila_Van_Loading_Transaction SET STATUS='REJECTED',LOCKED_BY=? WHERE LINEID=?");
            $q->execute([$owner, $header['LINEID']]);
            $q->closeCursor();
            if ($owns) $db->commit();
            return ['status'=>'REJECTED', 'duplicate'=>false];
        }
        if ($action === "lock") {
            if (
                $header["STATUS"] === "LOCKED" &&
                $ownsLock
            ) {
                if ((string) $header['LOCKED_BY'] !== $owner) {
                    $q = $db->prepare('UPDATE dbo.Aquila_Van_Loading_Transaction SET LOCKED_BY=? WHERE LINEID=?');
                    $q->execute([$owner, $header['LINEID']]);
                    $q->closeCursor();
                }
                if ($owns) {
                    $db->commit();
                }
                return ["status" => "LOCKED"];
            }
            if ($header["STATUS"] !== "ALLOCATED") {
                throw new InvalidArgumentException(
                    "Only allocated loading can be locked."
                );
            }
            $q = $db->prepare(
                "UPDATE dbo.Aquila_Van_Loading_Transaction SET STATUS='LOCKED',LOCKED_BY=? WHERE LINEID=? AND STATUS='ALLOCATED'"
            );
            $q->execute([$owner, $header["LINEID"]]);
            $q->closeCursor();
            if ($owns) {
                $db->commit();
            }
            return ["status" => "LOCKED"];
        }
        if ($header["STATUS"] === "APPROVED") {
            if ($owns) {
                $db->commit();
            }
            return ["status" => "APPROVED", "duplicate" => true];
        }
        if ($header["STATUS"] !== "LOCKED" || !$ownsLock) {
            throw new InvalidArgumentException(
                "Lock this loading with your account before accepting it."
            );
        }
        $lines = mobileVanDetails($db, $me, $id);
        if (!$lines) {
            throw new InvalidArgumentException("Loading has no items.");
        }
        if (count($lines) !== (int) $header['TOTAL_LINES']) {
            throw new InvalidArgumentException('Loading details are incomplete. Refresh the loading before accepting it.');
        }
        foreach ($lines as $line) {
            // Legacy lines can omit the van; the unique scoped header owns them.
            if (
                trim((string) $line["SELLER_ID"]) !== "" &&
                (string) $line["SELLER_ID"] !== (string) $me["sellerId"]
            ) {
                throw new InvalidArgumentException(
                    "A loading line belongs to another van."
                );
            }
            foreach (["CS", "SW", "IT"] as $unit) {
                if (
                    !is_numeric($line[$unit]) ||
                    (float) $line[$unit] < 0 ||
                    floor((float) $line[$unit]) !== (float) $line[$unit]
                ) {
                    throw new InvalidArgumentException(
                        "Loading has invalid quantities."
                    );
                }
            }
            $cs = (int) $line["CS"];
            $sw = (int) $line["SW"];
            $it = (int) $line["IT"];
            if ($cs + $sw + $it <= 0) {
                throw new InvalidArgumentException(
                    "Loading contains an empty item quantity."
                );
            }
            $pack = (float) $line["ITEM_PER_CASE"];
            $shrink = (float) $line["ITEM_PER_SW"];
            if (
                !is_numeric($line["ITEM_PER_CASE"]) ||
                $pack <= 0 ||
                !is_numeric($line["ITEM_PER_SW"]) ||
                $shrink < 0 ||
                ($sw > 0 && $shrink <= 0)
            ) {
                throw new InvalidArgumentException(
                    "Loading has invalid pack sizes for " .
                        $line["ITEM_CODE"] .
                        "."
                );
            }
            $key = array_merge(mobileVanScope($me), [
                $line["ITEM_CODE"],
                (string) $line["BATCH"]
            ]);
            $stock = mobileVanRows(
                $db,
                "SELECT * FROM dbo.Aquila_Van_Inventory WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND ITEM_ID=? AND COALESCE(BATCH,'')=?",
                $key
            );
            if (count($stock) > 1) {
                throw new InvalidArgumentException(
                    "Duplicate inventory rows exist for " .
                        $line["ITEM_CODE"] .
                        "."
                );
            }
            if ($stock) {
                $prior = $stock[0];
                if (
                    (float) $prior["ITEM_PER_CASE"] !== $pack ||
                    (float) $prior["ITEM_PER_SW"] !== $shrink
                ) {
                    throw new InvalidArgumentException(
                        "Inventory pack sizes differ for " .
                            $line["ITEM_CODE"] .
                            ". Correct the product setup first."
                    );
                }
                $q = $db->prepare(
                    "UPDATE dbo.Aquila_Van_Inventory SET CS=COALESCE(CS,0)+?,SW=COALESCE(SW,0)+?,IT=COALESCE(IT,0)+?,SIH_IT=(COALESCE(CS,0)+?)*ITEM_PER_CASE+(COALESCE(SW,0)+?)*ITEM_PER_SW+COALESCE(IT,0)+? WHERE LINE_ID=?"
                );
                $q->execute([$cs, $sw, $it, $cs, $sw, $it, $prior["LINE_ID"]]);
                $q->closeCursor();
            } else {
                $q = $db->prepare(
                    "INSERT INTO dbo.Aquila_Van_Inventory(COMPANY_ID,SITE_ID,SELLER_ID,ITEM_ID,DESCRIPTION,BATCH,CS,SW,IT,PRICE,ITEM_PER_CASE,ITEM_PER_SW,SIH_IT) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)"
                );
                $q->execute(
                    array_merge(mobileVanScope($me), [
                        $line["ITEM_CODE"],
                        $line["DESCRIPTION"],
                        $line["BATCH"],
                        $cs,
                        $sw,
                        $it,
                        $line["PRICE"],
                        $pack,
                        $shrink,
                        $cs * $pack + $sw * $shrink + $it
                    ])
                );
                $q->closeCursor();
            }
            $q = $db->prepare(
                "INSERT INTO dbo.Aquila_Stock_Ledger(COMPANY_ID,SITE_ID,ITEM_ID,DESCRIPTION,CS,SW,IT,TRANSACTION_ID,TRANSACTION_TYPE,REMARKS,DATE_PROCESS,TIME_PROCESS,USER_PROCESS) VALUES(?,?,?,?,?,?,?,?,'VAN ACCEPTANCE','ACCEPTANCE',?,?,?)"
            );
            $q->execute([
                $me["companyId"],
                $me["siteId"],
                $line["ITEM_CODE"],
                $line["DESCRIPTION"],
                $cs,
                $sw,
                $it,
                $id,
                date("Y-m-d"),
                date("H:i:s"),
                $me["sellerLogin"]
            ]);
            $q->closeCursor();
        }
        $q = $db->prepare(
            "UPDATE dbo.Aquila_Van_Loading_Transaction SET STATUS='APPROVED',LOCKED_BY=? WHERE LINEID=? AND STATUS='LOCKED' AND LOCKED_BY=?"
        );
        $q->execute([$owner, $header["LINEID"], $header['LOCKED_BY']]);
        if ($q->rowCount() !== 1) throw new RuntimeException('Loading status changed during acceptance. Retry Sync.');
        $q->closeCursor();
        if ($owns) {
            $db->commit();
        }
        return ["status" => "APPROVED", "duplicate" => false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function mobileVanUnload(PDO $db, array $me, array $body): array
{
    $request = (string) ($body["requestId"] ?? "");
    $items = $body["items"] ?? null;
    $warehouse = ""; // Assigned by the portal when processing this draft.
    if (
        !preg_match('/^[A-Za-z0-9-]{16,100}$/D', $request) ||
        !is_array($items) ||
        !$items
    ) {
        throw new InvalidArgumentException(
            "Select inventory and enter quantities to unload."
        );
    }
    $id =
        "VNR-M-" .
        substr(
            hash("sha256", json_encode([mobileVanScope($me), $request])),
            0,
            40
        );
    $owns = !$db->inTransaction();
    if ($owns) {
        $db->beginTransaction();
    }
    try {
        $saved = mobileVanRows(
            $db,
            "SELECT * FROM dbo.Aquila_Van_Return_Transaction WITH(UPDLOCK,HOLDLOCK) WHERE TRANSACTION_ID=?",
            [$id]
        );
        if ($saved) {
            if (
                count($saved) !== 1 ||
                [
                    (string) $saved[0]["COMPANY_ID"],
                    (string) $saved[0]["SITE_ID"],
                    (string) $saved[0]["VAN_ID"]
                ] !== array_map("strval", mobileVanScope($me))
            ) {
                throw new InvalidArgumentException("Return identity conflict.");
            }
            $expected = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    throw new InvalidArgumentException("Invalid unload line.");
                }
                $lineId = filter_var(
                    $item["lineId"] ?? null,
                    FILTER_VALIDATE_INT
                );
                if (!$lineId || isset($expected[$lineId])) {
                    throw new InvalidArgumentException(
                        "Invalid or duplicate inventory line."
                    );
                }
                $expected[$lineId] = [];
                foreach (["cs", "sw", "it"] as $unit) {
                    $value = filter_var(
                        $item[$unit] ?? null,
                        FILTER_VALIDATE_INT
                    );
                    if ($value === false || $value < 0) {
                        throw new InvalidArgumentException(
                            "Invalid unload quantity."
                        );
                    }
                    $expected[$lineId][] = $value;
                }
            }
            $details = mobileVanRows(
                $db,
                "SELECT LINEID_REF,CS,SW,IT FROM dbo.Aquila_Return_Stock_Detailed WHERE RETURN_STOCK_ID=?",
                [$id]
            );
            if (
                count($details) !== count($expected)
            ) {
                throw new InvalidArgumentException(
                    "This request was already saved with different details. Refresh before creating another return."
                );
            }
            foreach ($details as $detail) {
                if (
                    ($expected[(int) $detail["LINEID_REF"]] ?? null) !== [
                        (int) $detail["CS"],
                        (int) $detail["SW"],
                        (int) $detail["IT"]
                    ]
                ) {
                    throw new InvalidArgumentException(
                        "This request was already saved with different quantities. Refresh before creating another return."
                    );
                }
            }
            if ($owns) {
                $db->commit();
            }
            return ["id" => $id, "duplicate" => true];
        }
        $categories = mobileVanRows(
            $db,
            "SELECT DISTINCT CATEGORY FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND STATUS='ACTIVE'",
            mobileVanScope($me)
        );
        if (count($categories) !== 1) {
            throw new InvalidArgumentException(
                "Van pricing category is missing or ambiguous."
            );
        }
        $q = $db->prepare(
            "INSERT INTO dbo.Aquila_Van_Return_Transaction(COMPANY_ID,SITE_ID,TRANSACTION_ID,VAN_ID,WAREHOUSE_ID,DATE_PROCESS,STATUS) VALUES(?,?,?,?,?,?,'DRAFT')"
        );
        $q->execute([
            $me["companyId"],
            $me["siteId"],
            $id,
            $me["sellerId"],
            $warehouse,
            mobileTransactionDate($body)
        ]);
        $q->closeCursor();
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new InvalidArgumentException("Invalid unload line.");
            }
            $lineId = filter_var($item["lineId"] ?? null, FILTER_VALIDATE_INT);
            if (!$lineId || isset($seen[$lineId])) {
                throw new InvalidArgumentException(
                    "Invalid or duplicate inventory line."
                );
            }
            $seen[$lineId] = true;
            $qty = [];
            foreach (["cs", "sw", "it"] as $unit) {
                $value = filter_var($item[$unit] ?? null, FILTER_VALIDATE_INT);
                if ($value === false || $value < 0 || $value > 2147483647) {
                    throw new InvalidArgumentException(
                        "Unload quantities must be nonnegative whole numbers."
                    );
                }
                $qty[$unit] = $value;
            }
            if (array_sum($qty) <= 0) {
                throw new InvalidArgumentException("Enter an unload quantity.");
            }
            $stock = mobileVanRows(
                $db,
                "SELECT * FROM dbo.Aquila_Van_Inventory WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LINE_ID=?",
                array_merge(mobileVanScope($me), [$lineId])
            );
            if (count($stock) !== 1) {
                throw new InvalidArgumentException(
                    "Inventory line not found for your van."
                );
            }
            $row = $stock[0];
            foreach ($qty as $unit => $value) {
                if ($value > (float) $row[strtoupper($unit)]) {
                    throw new InvalidArgumentException(
                        "Unload quantity exceeds inventory for " .
                            $row["ITEM_ID"] .
                            "."
                    );
                }
            }
            $prices = mobileVanRows(
                $db,
                "SELECT DISTINCT p.CASE_COST,p.ITEM_COST,p.ITEMS_PER_SW FROM dbo.Aquilla_Category_Tier_Markup m INNER JOIN dbo.Aquila_ProductMaster p ON p.COMPANY_ID=m.COMPANY_ID AND p.ITEM_TIER=m.ITEM_TIER AND p.ITEMID=? WHERE m.COMPANY_ID=? AND m.CATEGORY=?",
                [$row["ITEM_ID"], $me["companyId"], $categories[0]["CATEGORY"]]
            );
            if (count($prices) !== 1) {
                throw new InvalidArgumentException(
                    "Return price is missing or ambiguous for " .
                        $row["ITEM_ID"] .
                        "."
                );
            }
            $price = $prices[0];
            foreach (["CASE_COST", "ITEM_COST", "ITEMS_PER_SW"] as $field) {
                if (!is_numeric($price[$field]) || (float) $price[$field] < 0) {
                    throw new InvalidArgumentException(
                        "Invalid return price or pack size."
                    );
                }
            }
            if ($qty["sw"] > 0 && (float) $price["ITEMS_PER_SW"] <= 0) {
                throw new InvalidArgumentException(
                    "Shrink-wrap pack size is missing."
                );
            }
            $total =
                $qty["cs"] * (float) $price["CASE_COST"] +
                ($qty["sw"] * (float) $price["ITEMS_PER_SW"] + $qty["it"]) *
                    (float) $price["ITEM_COST"];
            $q = $db->prepare(
                "INSERT INTO dbo.Aquila_Return_Stock_Detailed(RETURN_STOCK_ID,ITEM_ID,DESCRIPTION,CS,SW,IT,WAREHOUSE,SUB_WAREHOUSE,STATUS,LINEID_REF,BATCH_REF,TOTAL) VALUES(?,?,?,?,?,?,?,?,'PENDING',?,?,?)"
            );
            $q->execute([
                $id,
                $row["ITEM_ID"],
                $row["DESCRIPTION"],
                $qty["cs"],
                $qty["sw"],
                $qty["it"],
                "",
                "",
                $lineId,
                $row["BATCH"],
                round($total, 2)
            ]);
            $q->closeCursor();
        }
        if ($owns) {
            $db->commit();
        }
        return ["id" => $id, "duplicate" => false];
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function mobileVanProposalProducts(PDO $db,array $me,bool $withWarehouseStock=false): array {
    $accounts=mobileVanRows($db,"SELECT CATEGORY,DEFAULT_WH FROM dbo.Aquila_Seller
        WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LTRIM(RTRIM(SELLER_LOGIN))=?
        AND UPPER(LTRIM(RTRIM(STATUS))) IN ('ACTIVE','1','A')",
        [$me['companyId'],$me['siteId'],$me['sellerId'],trim((string)$me['sellerLogin'])]);
    if (count($accounts)!==1 || trim((string)$accounts[0]['CATEGORY'])==='') throw new InvalidArgumentException('Seller pricing category is missing or ambiguous.');
    $products=mobileVanRows($db,"WITH Products AS (
        SELECT ITEMID,DESCRIPTION,BRAND,VARIANT,CASE_BARCODE,IT_BARCODE,CASE_COST,ITEM_COST,ITEMS_PER_CASE,ITEMS_PER_SW,
            ROW_NUMBER() OVER(PARTITION BY ITEMID ORDER BY LINEID DESC) rn
        FROM dbo.Aquila_ProductMaster WHERE COMPANY_ID=? AND ITEM_TIER=? AND STATUS='ACTIVE')
        SELECT ITEMID,DESCRIPTION,BRAND,VARIANT,CASE_BARCODE,IT_BARCODE,CASE_COST,ITEM_COST,ITEMS_PER_CASE,ITEMS_PER_SW
        FROM Products WHERE rn=1 ORDER BY DESCRIPTION,ITEMID",[$me['companyId'],$accounts[0]['CATEGORY']]);
    if (!$withWarehouseStock) return $products;
    require_once __DIR__.'/catalog.php';
    $defaultWarehouse=trim((string)$accounts[0]['DEFAULT_WH']);
    $catalogProducts=[];
    foreach ($products as $product) $catalogProducts[]=['sku'=>(string)$product['ITEMID'],'itemsPerCase'=>$product['ITEMS_PER_CASE'],'itemsPerSw'=>$product['ITEMS_PER_SW']];
    // Informational only: use the seller's exact warehouse/sub-warehouse, as Booking does.
    $stock=dmsMobileBookingStock($db,[$me['companyId'],$me['siteId']],$defaultWarehouse,['products'=>$catalogProducts]);
    foreach ($products as $index=>&$product) {
        $product['warehouseStock']=$stock['products'][$index]['warehouseStock'];
        $product['warehouse']=$stock['warehouse'];
    }
    unset($product);
    return $products;
}
function mobileVanProposalId(string $subId,string $createdAt): string {
    $stamp=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.v\Z',$createdAt,new DateTimeZone('UTC'));
    if (!$stamp || $stamp->format('Y-m-d\TH:i:s.v\Z')!==$createdAt || $stamp->getTimestamp()>time()+30 || trim($subId)==='')
        throw new InvalidArgumentException('Invalid stock proposal creation time or seller identity.');
    $id='STP'.$subId.$stamp->setTimezone(new DateTimeZone('Asia/Manila'))->format('ymdHis');
    if (strlen($id)>150) throw new InvalidArgumentException('Stock proposal ID exceeds the supported length.');
    return $id;
}
function mobileVanSaveProposal(PDO $db,array $me,array $body): array {
    $request=(string)($body['requestId']??'');$createdAt=(string)($body['createdAt']??'');
    if (!preg_match('/^[A-Za-z0-9-]{16,100}$/D',$request) || !is_array($body['items']??null) || !$body['items'])
        throw new InvalidArgumentException('Select products and enter stock proposal quantities.');
    $id=mobileVanProposalId((string)$me['sellerSubId'],$createdAt);
    if (($body['id']??'')!==$id) throw new InvalidArgumentException('Stock proposal ID does not match its seller and creation time.');
    $items=[];
    foreach ($body['items'] as $line) {
        if (!is_array($line)) throw new InvalidArgumentException('Invalid stock proposal line.');
        $sku=trim((string)($line['sku']??''));
        if ($sku==='' || isset($items[$sku])) throw new InvalidArgumentException('Invalid or duplicate proposal product.');
        $qty=[];
        foreach (['cs','sw','it'] as $unit) {
            $value=filter_var($line[$unit]??null,FILTER_VALIDATE_INT);
            if ($value===false || $value<0 || $value>2147483647) throw new InvalidArgumentException('Proposal quantities must be nonnegative whole numbers.');
            $qty[$unit]=$value;
        }
        if (array_sum($qty)<=0) throw new InvalidArgumentException('Enter a quantity for each selected proposal product.');
        $items[$sku]=$qty;
    }
    ksort($items,SORT_STRING);
    $identity='MOBILE-PROPOSAL:'.hash('sha256',json_encode([mobileVanScope($me),$me['sellerSubId'],$me['sellerLogin'],$request,$createdAt,$items]));
    $owns=!$db->inTransaction();if ($owns) $db->beginTransaction();
    try {
        $lock=$db->prepare("SET NOCOUNT ON;DECLARE @r int;EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=5000;SELECT @r");
        $lock->execute(['MOBILE_PROPOSAL:'.$id]);$result=$lock->fetchColumn();$lock->closeCursor();
        if ((int)$result<0) throw new RuntimeException('Stock proposal is busy. Retry Sync.');
        $saved=mobileVanRows($db,'SELECT COMPANY_ID,SITE_ID,SELLER_ID,STATUS,REMARKS FROM dbo.Aquila_Van_Loading_Transaction WITH(UPDLOCK,HOLDLOCK) WHERE LOADING_ID=?',[$id]);
        if ($saved) {
            if (count($saved)!==1 || [(string)$saved[0]['COMPANY_ID'],(string)$saved[0]['SITE_ID'],(string)$saved[0]['SELLER_ID']]!==array_map('strval',mobileVanScope($me))
                || !hash_equals($identity,(string)$saved[0]['REMARKS'])) throw new InvalidArgumentException('Stock proposal ID already exists with different details. Nothing was changed.');
            if ($owns) $db->commit();return ['id'=>$id,'status'=>(string)$saved[0]['STATUS'],'duplicate'=>true];
        }
        $products=[];foreach (mobileVanProposalProducts($db,$me) as $product) $products[trim((string)$product['ITEMID'])]=$product;
        $rows=[];$amount=0.0;
        foreach ($items as $sku=>$qty) {
            if (!isset($products[$sku])) throw new InvalidArgumentException('A proposal product is no longer active for this van.');
            $p=$products[$sku];$case=$p['ITEMS_PER_CASE'];$sw=$p['ITEMS_PER_SW'];
            foreach ([['cs',$case,$p['CASE_COST']],['sw',$sw,$p['ITEM_COST']],['it',1,$p['ITEM_COST']]] as $check) {
                if ($qty[$check[0]] && (!is_numeric($check[1]) || (float)$check[1]<1 || floor((float)$check[1])!=(float)$check[1]
                    || !is_numeric($check[2]) || (float)$check[2]<0)) throw new InvalidArgumentException('Proposal product price or packing is invalid: '.$sku);
            }
            $totalItems=$qty['cs']*(int)$case+$qty['sw']*(int)$sw+$qty['it'];
            if ($totalItems>2147483647) throw new InvalidArgumentException('Stock proposal quantity is too large.');
            $csAmount=round($qty['cs']*(float)$p['CASE_COST'],2);
            $itAmount=round(($qty['sw']*(int)$sw+$qty['it'])*(float)$p['ITEM_COST'],2);
            $amount+=$csAmount+$itAmount;
            $rows[]=[$me['sellerId'],$id,(string)($p['IT_BARCODE']??''),$sku,$p['DESCRIPTION'],'DEFAULT',$qty['cs'],$qty['sw'],$qty['it'],
                (float)$p['ITEM_COST'],$case,$sw,$totalItems,'0',$csAmount,$itAmount];
        }
        $date=(new DateTimeImmutable($createdAt))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d');
        $header=$db->prepare("INSERT dbo.Aquila_Van_Loading_Transaction(COMPANY_ID,SITE_ID,SELLER_ID,LOADING_ID,DATE_CREATED,AMOUNT,TOTAL_LINES,STATUS,IS_SYNC,WAREHOUSE_CODE,RECON_ID,REMARKS)
            VALUES(?,?,?,?,?,?,?,'PENDING','0',NULL,'0',?)");
        $header->execute([$me['companyId'],$me['siteId'],$me['sellerId'],$id,$date,round($amount,2),count($rows),$identity]);
        $detail=$db->prepare('INSERT dbo.Aquila_Van_Loading_Details(SELLER_ID,TRANSACTION_ID,BARCODE,ITEM_CODE,DESCRIPTION,BATCH,CS,SW,IT,PRICE,ITEM_PER_CASE,ITEM_PER_SW,SIH_IT,IS_SYNCED,TOTAL_CS_AMOUNT,TOTAL_IT_AMOUNT) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($rows as $row) $detail->execute($row);
        if ($owns) $db->commit();return ['id'=>$id,'status'=>'PENDING','duplicate'=>false];
    } catch (Throwable $error) {if ($owns && $db->inTransaction()) $db->rollBack();throw $error;}
}

function mobileVanProposals(PDO $db,array $me): array {
    return mobileVanRows($db,"SELECT LOADING_ID,DATE_CREATED,AMOUNT,TOTAL_LINES,STATUS
        FROM dbo.Aquila_Van_Loading_Transaction WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=?
          AND LOADING_ID LIKE 'STP%' AND STATUS IN ('PENDING','ALLOCATED','LOCKED','APPROVED','REJECTED','CANCELLED','REMOVED')
        ORDER BY DATE_CREATED DESC,LINEID DESC",mobileVanScope($me));
}
function mobileVanProposalDetails(PDO $db,array $me,string $id): array {
    if (strpos($id,'STP')!==0) throw new InvalidArgumentException('Select a stock proposal.');
    $header=mobileVanHeader($db,$me,$id);
    $items=mobileVanRows($db,"SELECT d.ITEM_CODE,d.DESCRIPTION,d.BATCH,d.BARCODE,d.CS,d.SW,d.IT,d.PRICE,d.TOTAL_CS_AMOUNT,d.TOTAL_IT_AMOUNT,
        b.CASE_BARCODE,b.IT_BARCODE FROM dbo.Aquila_Van_Loading_Details d OUTER APPLY (
          SELECT CASE WHEN MIN(NULLIF(CASE_BARCODE,''))=MAX(NULLIF(CASE_BARCODE,'')) THEN MAX(NULLIF(CASE_BARCODE,'')) END CASE_BARCODE,
                 CASE WHEN MIN(NULLIF(IT_BARCODE,''))=MAX(NULLIF(IT_BARCODE,'')) THEN MAX(NULLIF(IT_BARCODE,'')) END IT_BARCODE
          FROM dbo.Aquila_Item_Barcodes WHERE COMPANY_IDS=? AND ITEM_ID=d.ITEM_CODE
        ) b WHERE d.TRANSACTION_ID=? ORDER BY d.LINE_ID",[$me['companyId'],$id]);
    return ['header'=>array_intersect_key($header,array_flip(['LOADING_ID','DATE_CREATED','AMOUNT','TOTAL_LINES','STATUS'])),'items'=>$items];
}
