<?php
declare(strict_types=1);
require_once __DIR__.'/../../DB/seller_code.php';
require_once __DIR__ . "/catalog.php";
require_once __DIR__ . "/transaction_date.php";

// Synced receipts belong to the seller account, regardless of the encoding phone.
function dmsMobileBookingReceipts(PDO $db, array $me, string $date, ?string $from = null): array {
    $query=$db->prepare("SELECT RequestId,CustomerId,Receipt FROM dbo.DMS_Mobile_Orders
        WHERE CompanyId=? AND SiteId=? AND SellerLogin=? AND Mode='book'");
    $query->execute([$me['companyId'],$me['siteId'],$me['sellerLogin']]);
    $bookings=[];
    try {
        while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
            $receipt=json_decode((string)$row['Receipt'],true);
            if (!is_array($receipt) || !empty($receipt['cancelled'])) continue;
            $day=(string)($receipt['date']??'');
            if ($day<($from??$date) || $day>$date || !isset($receipt['total']) || !is_numeric($receipt['total'])) continue;
            $bookings[]=['id'=>(string)$row['RequestId'],'date'=>$day,'amount'=>(float)$receipt['total'],
                'customer'=>trim((string)($row['CustomerId']??$receipt['customer']??'')),
                'customerName'=>(string)($receipt['customerName']??''),'receipt'=>$receipt];
        }
    } finally {$query->closeCursor();}
    return $bookings;
}

function dmsMobileOrderMetadata(PDO $db, array $me, array $body): array {
    $metadata = [];
    if (isset($body['createdAt'])) {
        $createdAt = (string) $body['createdAt'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D', $createdAt)) {
            throw new InvalidArgumentException('Invalid invoice creation time.');
        }
        $metadata['createdAt'] = $createdAt;
    }
    if (array_key_exists('sellerCode',$body)) {
        $query=$db->prepare('SELECT LINEID,seller_code FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LTRIM(RTRIM(SELLER_LOGIN))=?');
        $query->execute([$me['companyId'],$me['siteId'],$me['sellerId'],$me['sellerLogin']]);$accounts=$query->fetchAll(PDO::FETCH_ASSOC);$query->closeCursor();
        if (count($accounts)!==1) throw new InvalidArgumentException('Transaction seller identity is unavailable.');
        $metadata['sellerCode']=dmsMobileDocumentSeller($accounts[0],$body);
    }
    if (isset($body['invoiceNumber'])) {
        $q = $db->prepare('SELECT LINEID FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LTRIM(RTRIM(SELLER_LOGIN))=?');
        $q->execute([$me['companyId'], $me['siteId'], $me['sellerId'], $me['sellerLogin']]);
        $sellers = $q->fetchAll(PDO::FETCH_COLUMN);
        $q->closeCursor();
        if (count($sellers) !== 1 || !isset($metadata['createdAt'])) throw new InvalidArgumentException('Invoice seller identity is unavailable.');
        $created = new DateTimeImmutable($metadata['createdAt']);
        $expected = 'CS' . ($metadata['sellerCode']??$sellers[0]) . $created->setTimezone(new DateTimeZone('Asia/Manila'))->format('YmdHis');
        if ($body['mode'] !== 'pick' || !hash_equals($expected, (string) $body['invoiceNumber'])) {
            throw new InvalidArgumentException('Invoice number must match the seller identity and creation time.');
        }
        $metadata['invoiceNumber'] = $expected;
    }
    if (isset($body['location'])) {
        $location = $body['location'];
        if (!is_array($location) || !isset($location['capturedAt']) || !array_key_exists('splitBill', $location) || !is_bool($location['splitBill'])) {
            throw new InvalidArgumentException('Invalid order distance confirmation.');
        }
        foreach (['latitude'=>90, 'longitude'=>180, 'accuracy'=>100000, 'distanceMeters'=>50000000] as $field=>$limit) {
            if (!array_key_exists($field, $location) || ($location[$field] !== null &&
                (!is_numeric($location[$field]) || !is_finite((float) $location[$field]) || abs((float) $location[$field]) > $limit ||
                (in_array($field, ['accuracy','distanceMeters'], true) && (float) $location[$field] < 0)))) {
                throw new InvalidArgumentException('Invalid order location: ' . $field);
            }
        }
        $metadata['location'] = array_intersect_key($location, array_flip(['latitude','longitude','accuracy','distanceMeters','capturedAt','splitBill']));
    }
    return $metadata;
}

function dmsMobileReceipt(
    PDO $db,
    array $scope,
    string $id,
    string $login
): ?array {
    $query = $db->prepare(
        "SELECT SellerLogin,Receipt FROM dbo.DMS_Mobile_Orders WHERE CompanyId=? AND SiteId=? AND RequestId=?"
    );
    $query->execute([$scope[0], $scope[1], $id]);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    if (!$row) {
        return null;
    }
    if (!hash_equals((string) $row["SellerLogin"], $login)) {
        throw new InvalidArgumentException(
            "This order belongs to another seller."
        );
    }
    return json_decode($row["Receipt"], true);
}

function dmsMobileCompleteOrder(
    PDO $db,
    array $me,
    array $account,
    array $body
): array {
    $scope = [$me["companyId"], $me["siteId"]];
    $id = (string) ($body["requestId"] ?? "");
    $customer = trim((string) ($body["customer"] ?? ""));
    $mode = (string) ($body["mode"] ?? "");
    $van = trim((string) $me["sellerId"]);
    $seller = trim((string) $account["SELLER_SUB_ID"]);
    if (
        !preg_match('/^MO[0-9a-f]{26}$/D', $id) ||
        !in_array($mode, ["pick", "book", "bad"], true) ||
        $customer === "" ||
        $van === "" ||
        $seller === ""
    ) {
        throw new InvalidArgumentException("Invalid order identity.");
    }
    $input = $body["lines"] ?? null;
    if (!is_array($input) || !$input || count($input) > 3000) {
        throw new InvalidArgumentException(
            "Add order lines before proceeding."
        );
    }
    $normalized = [];
    $seen = [];
    foreach ($input as $line) {
        $sku = trim((string) ($line["sku"] ?? ""));
        $unit = (string) ($line["unit"] ?? "");
        $quantity = $line["quantity"] ?? null;
        $price = $line["price"] ?? null;
        if (
            $sku === "" ||
            !in_array($unit, ["CS", "SW", "IT"], true) ||
            !is_int($quantity) ||
            $quantity < 1 ||
            $quantity > 2147483647 ||
            !is_numeric($price) ||
            $price < 0 ||
            !is_finite((float) $price)
        ) {
            throw new InvalidArgumentException(
                "Invalid SKU, unit, price or quantity."
            );
        }
        $key = $sku . ":" . $unit;
        if (isset($seen[$key])) {
            throw new InvalidArgumentException("Duplicate SKU and unit.");
        }
        $seen[$key] = true;
        $normalized[] = [
            "sku" => $sku,
            "unit" => $unit,
            "quantity" => $quantity,
            "price" => round((float) $price, 2),
        ];
    }
    usort($normalized, static function ($a, $b) {
        return strcmp(
            $a["sku"] . ":" . $a["unit"],
            $b["sku"] . ":" . $b["unit"]
        );
    });
    $metadata = dmsMobileOrderMetadata($db, $me, $body);
    $identity = [$customer, $mode, !empty($body['isDeviate']), $normalized];
    if ($metadata) $identity[] = $metadata;
    $hash = hash('sha256', json_encode($identity));
    $owns = !$db->inTransaction();
    if ($owns) {
        $db->exec("SET TRANSACTION ISOLATION LEVEL SERIALIZABLE");
        $db->beginTransaction();
    }
    try {
        $lock = $db->prepare(
            "DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=5000; SELECT @r AS result"
        );
        $lock->execute([
            "MOBILE_ORDER:" . $scope[0] . ":" . $scope[1] . ":" . $id,
        ]);
        $locked = $lock->fetchColumn();
        $lock->closeCursor();
        if ((int) $locked < 0) {
            throw new RuntimeException("Order is busy. Retry.");
        }
        $query = $db->prepare(
            "SELECT PayloadHash,Receipt FROM dbo.DMS_Mobile_Orders WHERE CompanyId=? AND SiteId=? AND RequestId=?"
        );
        $query->execute([$scope[0], $scope[1], $id]);
        $saved = $query->fetch(PDO::FETCH_ASSOC);
        $query->closeCursor();
        if ($saved !== false) {
            if (!empty(json_decode((string)$saved['Receipt'],true)['cancelled'])) throw new InvalidArgumentException('This booking was cancelled and cannot be uploaded.');
            if (!hash_equals((string) $saved['PayloadHash'], $hash)) {
                throw new InvalidArgumentException(
                    "This order was already saved with different contents. Reopen its invoice."
                );
            }
            $receipt = dmsMobileReceipt($db, $scope, $id, $me["sellerLogin"]);
            if ($owns) {
                $db->commit();
            }
            return $receipt;
        }
        // Keep the device request key stable for retries; bookings have a business order ID.
        $requestId = $id;
        if ($mode === 'book') {
            if (empty($metadata['createdAt'])) throw new InvalidArgumentException('Booking creation time is required.');
            $created = new DateTimeImmutable($metadata['createdAt']);
            if (!preg_match('/^[1-9][0-9]*$/D', (string)$account['LINEID'])) throw new InvalidArgumentException('Seller LINEID is unavailable.');
            $id = '2' . dmsMobileDocumentSeller($account,$body) . $created->setTimezone(new DateTimeZone('Asia/Manila'))->format('ymdHis');
            $orderLock = $db->prepare("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=5000; SELECT @r");
            $orderLock->execute(['MOBILE_BOOKING:' . $scope[0] . ':' . $scope[1] . ':' . $id]);
            $orderLocked = (int)$orderLock->fetchColumn(); $orderLock->closeCursor();
            if ($orderLocked < 0) throw new RuntimeException('Booking is busy. Retry Sync.');
            $duplicate = $db->prepare('SELECT COUNT(*) FROM dbo.Aquila_Sales_Order_Transactions WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=?');
            $duplicate->execute([$scope[0], $scope[1], $id]);
            $exists = (int)$duplicate->fetchColumn(); $duplicate->closeCursor();
            if ($exists) throw new InvalidArgumentException('Another booking has the same seller and creation second. Review the booking before retrying.');
        }
        $invoiceNumber = $metadata['invoiceNumber'] ?? $id;
        if (isset($metadata['invoiceNumber'])) {
            $invoiceLock = $db->prepare("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=5000; SELECT @r result");
            $invoiceLock->execute(['MOBILE_INVOICE:' . $scope[0] . ':' . $scope[1] . ':' . $invoiceNumber]);
            $lockedInvoice = $invoiceLock->fetchColumn(); $invoiceLock->closeCursor();
            if ((int) $lockedInvoice < 0) throw new RuntimeException('Invoice is busy. Retry Sync.');
            $duplicate = $db->prepare('SELECT TRANSACTION_ID FROM dbo.Aquila_Sales_Order_Transactions WHERE COMPANY_ID=? AND SITE_ID=? AND INVOICE_NUMBER=?');
            $duplicate->execute([$scope[0], $scope[1], $invoiceNumber]);
            $existing = $duplicate->fetchAll(PDO::FETCH_COLUMN); $duplicate->closeCursor();
            if ($existing) throw new InvalidArgumentException('This invoice number already belongs to another transaction.');
        }
        $date = mobileTransactionDate($body);
        $approvedSyncSkus=$mode==='bad'?[]:dmsMobileApprovedSavedOrderSkus($db,$scope,
            (string)($metadata['createdAt']??''),array_values(array_unique(array_column($normalized,'sku'))));
        $catalog = dmsMobileCatalog(
            $db,
            $scope,
            $seller,
            $customer,
            $van,
            $mode === "bad",
            $date,
            $approvedSyncSkus
        );
        $products = [];
        foreach ($catalog["products"] as $product) {
            $products[$product["sku"]] = $product;
        }
        $query = $db->prepare(
            "SELECT CUSTOMER_NAME FROM dbo.Aquila_Customers WHERE COMPANY_ID=? AND SITE_ID=? AND STORE_CODE=?"
        );
        $query->execute([$scope[0], $scope[1], $customer]);
        $customerName = (string) $query->fetchColumn();
        $query->closeCursor();
        $date = mobileTransactionDate($body);
        $lines = [];
        $total = 0.0;
        $grossTotal = 0.0;
        $discountTotal = 0.0;
        $calendar = $db->prepare(
            "SELECT DISTINCT LTRIM(RTRIM(WEEK_NUMBER)) FROM dbo.Aquila_Ivy_Calendar WHERE CALENDAR_DATE=?"
        );
        $calendar->execute([$date]);
        $weeks = $calendar->fetchAll(PDO::FETCH_COLUMN);
        $calendar->closeCursor();
        if (
            count($weeks) !== 1 ||
            !in_array((string) $weeks[0], ["1", "2", "3", "4", "5"], true)
        ) {
            throw new InvalidArgumentException(
                "Local coverage calendar is not ready."
            );
        }
        $week = "WEEK" . (int) $weeks[0];
        $day = strtoupper((new DateTimeImmutable($date))->format("l"));
        $schedule = $db->prepare(
            "SELECT TOP 1 1 FROM dbo.Aquila_Coverage WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND CUSTOMER_ID=? AND STATUS='ACTIVE' AND [{$week}]=1 AND [{$day}]=1"
        );
        $schedule->execute([$scope[0], $scope[1], $seller, $customer]);
        $isDeviate = !$schedule->fetchColumn();
        $schedule->closeCursor();
        foreach ($normalized as $line) {
            $product = $products[$line["sku"]] ?? null;
            if (!$product) {
                throw new InvalidArgumentException(
                    "SKU is no longer actively SFA mapped: " . $line["sku"]
                );
            }
            $unit = $line["unit"];
            $factor =
                $unit === "CS"
                    ? $product["itemsPerCase"]
                    : ($unit === "SW"
                        ? $product["itemsPerSw"]
                        : 1);
            $price =
                $unit === "CS"
                    ? $product["casePrice"]
                    : ($unit === "SW"
                        ? ($product["itemPrice"] === null
                            ? null
                            : $product["itemPrice"] * $factor)
                        : $product["itemPrice"]);
            if (
                !$factor ||
                floor($factor) != $factor ||
                $factor < 1 ||
                $price === null ||
                $price < 0 ||
                abs(round((float) $price, 2) - $line["price"]) > 0.001
            ) {
                throw new InvalidArgumentException(
                    "Packing or price changed. Review " .
                        $line["sku"] .
                        " again."
                );
            }
            // SQL decimal pack sizes arrive as floats. Validate above, then use
            // integer item units throughout stock conversion under PHP 7.2 strict types.
            $factor = (int) $factor;
            if ($line["quantity"] * $factor > 2147483647) {
                throw new InvalidArgumentException(
                    "Quantity exceeds supported item units."
                );
            }
            $tax = $product["taxRate"] ?? 0;
            if ($tax === null || $tax === "") {
                $tax = 0;
            }
            if (!is_numeric($tax) || $tax < 0 || $tax > 100) {
                throw new InvalidArgumentException(
                    "Product tax rate is invalid: " . $line["sku"]
                );
            }
            $remaining = $line["quantity"];
            $allocations = [];
            if ($mode !== "book") {
                $stock = $db->prepare(
                    "SELECT LINE_ID,BATCH,CS,SW,IT,ITEM_PER_CASE,ITEM_PER_SW FROM dbo.Aquila_Van_Inventory WITH(UPDLOCK,HOLDLOCK) WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND ITEM_ID=? ORDER BY LINE_ID"
                );
                $stock->execute([$scope[0], $scope[1], $van, $line["sku"]]);
                $rows = $stock->fetchAll(PDO::FETCH_ASSOC);
                $stock->closeCursor();
                foreach ($rows as $row) {
                    if (!$remaining) {
                        break;
                    }
                    $perCase = (int) $row["ITEM_PER_CASE"];
                    $perSw = (int) $row["ITEM_PER_SW"];
                    if (
                        $perCase < 1 ||
                        $perSw < 0 ||
                        ($row["SW"] > 0 && $perSw < 1) ||
                        min(
                            (int) $row["CS"],
                            (int) $row["SW"],
                            (int) $row["IT"]
                        ) < 0
                    ) {
                        throw new InvalidArgumentException(
                            "Van packing or stock is invalid: " . $line["sku"]
                        );
                    }
                    if (
                        $perCase != (int) $product["itemsPerCase"] ||
                        $perSw != (int) $product["itemsPerSw"]
                    ) {
                        throw new InvalidArgumentException(
                            "Van and product packing differ: " . $line["sku"]
                        );
                    }
                    $available =
                        (int) $row["CS"] * $perCase +
                        (int) $row["SW"] * $perSw +
                        (int) $row["IT"];
                    $take = min($remaining, (int) floor($available / $factor));
                    if (!$take) {
                        continue;
                    }
                    $balance = $available - $take * $factor;
                    $cs = intdiv($balance, $perCase);
                    $rest = $balance % $perCase;
                    $sw = $perSw > 0 ? intdiv($rest, $perSw) : 0;
                    $it = $perSw > 0 ? $rest % $perSw : $rest;
                    $update = $db->prepare(
                        "UPDATE dbo.Aquila_Van_Inventory SET CS=?,SW=?,IT=?,SIH_IT=? WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND LINE_ID=?"
                    );
                    $update->execute([
                        $cs,
                        $sw,
                        $it,
                        $balance,
                        $scope[0],
                        $scope[1],
                        $van,
                        $row["LINE_ID"],
                    ]);
                    if ($update->rowCount() !== 1) {
                        throw new RuntimeException(
                            "Van stock changed during fulfillment."
                        );
                    }
                    $allocations[] = [
                        "batch" => (string) $row["BATCH"],
                        "quantity" => $take,
                    ];
                    $remaining -= $take;
                }
                if ($remaining) {
                    throw new InvalidArgumentException(
                        "Insufficient convertible stock in a single batch for " .
                            $line["sku"] .
                            ". Reduce the quantity or use smaller units."
                    );
                }
            } else {
                $allocations[] = ["batch" => "DEFAULT", "quantity" => $remaining];
            }
            $discountRemaining =
                $mode === "bad"
                    ? 0
                    : round(
                        ($line["quantity"] *
                            (float) $price *
                            $catalog["storeDiscount"]) /
                            100,
                        2
                    );
            foreach ($allocations as $allocationIndex => $allocation) {
                $quantity = $allocation["quantity"];
                $qty = ["CS" => 0, "SW" => 0, "IT" => 0];
                $qty[$unit] = $quantity;
                $gross = round($quantity * (float) $price, 2);
                $discount =
                    $mode === "bad"
                        ? 0
                        : ($allocationIndex === count($allocations) - 1
                            ? $discountRemaining
                            : round(
                                ($gross * $catalog["storeDiscount"]) / 100,
                                2
                            ));
                $discountRemaining -= $discount;
                $net = $gross - $discount;
                $exVat = round($net / (1 + (float) $tax / 100), 2);
                if ($mode === "bad") {
                    $insert = $db->prepare(
                        "INSERT INTO dbo.Aquila_Recon_BO(COMPANY_ID,SITE_ID,BO_ID,DATE_PROCESS,VAN_ID,ITEM_ID,DESCRIPTION,CS,SW,IT,AMOUNT,STATUS) VALUES(?,?,?,?,?,?,?,?,?,?,?,'PENDING')"
                    );
                    $insert->execute([
                        $scope[0],
                        $scope[1],
                        $id,
                        $date,
                        $van,
                        $line["sku"],
                        $product["description"],
                        $qty["CS"],
                        $qty["SW"],
                        $qty["IT"],
                        $gross,
                    ]);
                } else {
                    $insert = $db->prepare(
                        "INSERT INTO dbo.Aquila_Sales_Order_Details(COMPANY_ID,SITE_ID,TRANSACTION_ID,ITEM_ID,BATCH,DESCRIPTION,CS,SW,IT,ALLOCATED_CS,ALLOCATED_SW,ALLOCATED_IT,CS_AMOUNT,SW_AMOUNT,IT_AMOUNT,TOTAL_AMOUNT,TAX_AMOUNT,TOTAL,DISCOUNT,TAX,IT_PER_CS,IT_PER_SW,STATUS,DISCOUNT_AMOUNT) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
                    );
                    $insert->execute([
                        $scope[0],
                        $scope[1],
                        $id,
                        $line["sku"],
                        $allocation["batch"],
                        $product["description"],
                        $qty["CS"],
                        $qty["SW"],
                        $qty["IT"],
                        $mode === "pick" ? $qty["CS"] : 0,
                        $mode === "pick" ? $qty["SW"] : 0,
                        $mode === "pick" ? $qty["IT"] : 0,
                        $unit === "CS" ? $gross : 0,
                        $unit === "SW" ? $gross : 0,
                        $unit === "IT" ? $gross : 0,
                        $gross,
                        $net - $exVat,
                        $net,
                        $catalog["storeDiscount"],
                        $tax,
                        $product["itemsPerCase"],
                        $product["itemsPerSw"],
                        $mode === "pick" ? "PROCESSED" : "ORDERED",
                        $discount,
                    ]);
                    if ($mode === "pick") {
                        $invoice = $db->prepare(
                            "INSERT INTO dbo.Aquila_Invoice_lines(COMPANY_ID,SITE_ID,TRANSACTION_ID,TRANSACTION_DATE,INVOICE_NUMBER,ITEM_ID,DESCRIPTION,QTY,UOM,AMOUNT,EX_VAT,TOTAL,DISCOUNT,TOTAL_AMOUNT,FINAL_QTY,TOTAL_IT,BATCH,INV_UOM,ITEM_DISCOUNT,RETURN_QTY,RETURN_AMOUNT,QTY_TO_RETURN,AMOUNT_TO_RETURN) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,0,0,0,0)"
                        );
                        $invoice->execute([
                            $scope[0],
                            $scope[1],
                            $id,
                            $date,
                            $invoiceNumber,
                            $line["sku"],
                            $product["description"],
                            $quantity,
                            $unit,
                            $gross,
                            $exVat,
                            $gross,
                            $discount,
                            $net,
                            $quantity,
                            $quantity * $factor,
                            $allocation["batch"],
                            $unit,
                        ]);

                    }
                }
                if ($mode !== "book") {
                    $ledger = $db->prepare(
                        "INSERT INTO dbo.Aquila_Stock_Ledger(COMPANY_ID,SITE_ID,ITEM_ID,DESCRIPTION,CS,SW,IT,TRANSACTION_ID,TRANSACTION_TYPE,REMARKS,DATE_PROCESS,TIME_PROCESS,DATE_TIME_PROCESS,USER_PROCESS) VALUES(?,?,?,?,?,?,?,?,?,?,DATEADD(hour,8,SYSUTCDATETIME()),DATEADD(hour,8,SYSUTCDATETIME()),DATEADD(hour,8,SYSUTCDATETIME()),?)"
                    );
                    $ledger->execute([
                        $scope[0], $scope[1], $line["sku"], $product["description"],
                        -$qty["CS"], -$qty["SW"], -$qty["IT"], $id,
                        $mode === "bad" ? "MOBILE BAD ORDER" : "MOBILE VAN SALE",
                        $van . " / " . $customer . " / " . $allocation["batch"], $me["sellerLogin"],
                    ]);
                    $ledger->closeCursor();
                }
                $lines[] = [
                    "sku" => $line["sku"],
                    "description" => $product["description"],
                    "unit" => $unit,
                    "quantity" => $quantity,
                    "price" => (float) $price,
                    "batch" => $allocation["batch"],
                ];
                $total += $net;
                $grossTotal += $gross;
                $discountTotal += $discount;
            }
        }
        $schemeDiscount=$mode!=='bad'?dmsMobileApplySchemes($db,$scope,$id,$catalog['schemes']??[],$mode==='book'):0.0;
        $total=round($total-$schemeDiscount,2);
        if ($total<0) throw new InvalidArgumentException('Scheme discounts exceed the invoice amount. Review Scheme Setup.');
        if ($mode !== "bad") {
            $header = $db->prepare(
                "INSERT INTO dbo.Aquila_Sales_Order_Transactions(COMPANY_ID,SITE_ID,TRANSACTION_ID,INVOICE_TYPE,INVOICE_NUMBER,TRANSACTION_DATE,SELLER_ID,SELLER_NAME,CUSTOMER_ID,CUSTOMER_NAME,WAREHOUSE_ID,WAREHOUSE_CODE,STORE_DISCOUNT,DISCOUNT,TOTAL_AMOUNT,INVOICE_AMOUNT,STATUS,PO_NUMBER,CREATED_BY,ORDER_DATE) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)"
            );
            $header->execute([
                $scope[0],
                $scope[1],
                $id,
                $mode === "book" ? "PORTAL" : "MOBILE",
                $mode === "pick" ? $invoiceNumber : null,
                $date,
                $seller,
                $seller,
                $customer,
                $customerName,
                $van,
                $van,
                $catalog["storeDiscount"],
                $discountTotal,
                $total,
                $mode === "pick" ? $total : 0,
                $mode === "pick" ? "INVOICED" : "ORDERED",
                "-",
                $me["sellerLogin"],
                $date,
            ]);
        }
        $receipt = [
            "companyName" => $catalog['companyName'] ?? '',
            "schemeContext" => [
                "products" => array_map(static function ($product) {
                    return array_intersect_key($product, array_flip(['sku','description','casePrice','itemPrice','itemsPerCase','itemsPerSw']));
                }, array_values(array_filter($catalog['products'], static function ($product) use ($lines) {
                    foreach ($lines as $line) if ($line['sku'] === $product['sku']) return true;
                    return false;
                }))),
                "schemes" => $mode === 'bad' ? [] : ($catalog['schemes'] ?? []),
            ],
            "id" => $requestId,
            "orderId" => $id,
            "mode" => $mode,
            "customer" => $customer,
            "customerName" => $customerName,
            "date" => $date,
            "total" => round($total, 2),
            "subtotal" => round($grossTotal, 2),
            "discount" => round($discountTotal+$schemeDiscount, 2),
            "customerDiscount" => round($discountTotal, 2),
            "customerDiscountRate" => $mode === "bad" ? 0 : $catalog["storeDiscount"],
            "schemeDiscount" => $schemeDiscount,
            "isDeviate" => $isDeviate,
            "lines" => $lines,
        ];
        $receipt = array_merge($receipt, $metadata);
        $save = $db->prepare(
            "INSERT INTO dbo.DMS_Mobile_Orders(CompanyId,SiteId,RequestId,SellerLogin,CustomerId,Mode,PayloadHash,Receipt) VALUES(?,?,?,?,?,?,?,?)"
        );
        $save->execute([
            $scope[0],
            $scope[1],
            $requestId,
            $me["sellerLogin"],
            $customer,
            $mode,
            $hash,
            json_encode(
                $receipt,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
        ]);
        if ($owns) {
            $db->commit();
        }
        return $receipt;
    } catch (Throwable $error) {
        if ($owns && $db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

// Reserve a cancelled request under the same lock as order creation. No stock/header is posted.
function dmsMobileCancelUnsentBooking(PDO $db,array $me,array $body):array {
    $id=(string)($body['id']??'');$customer=trim((string)($body['customer']??''));
    if(!preg_match('/^MO[0-9a-f]{26}$/D',$id)||$customer==='')throw new InvalidArgumentException('Invalid booking cancellation.');
    $scope=[$me['companyId'],$me['siteId']];$owns=!$db->inTransaction();if($owns)$db->beginTransaction();
    try{
        $query=$db->prepare("DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=5000; SELECT @r");
        $query->execute(['MOBILE_ORDER:'.$scope[0].':'.$scope[1].':'.$id]);$locked=(int)$query->fetchColumn();$query->closeCursor();
        if($locked<0)throw new RuntimeException('The booking is syncing. Please retry cancellation.');
        $query=$db->prepare('SELECT SellerLogin,Receipt FROM dbo.DMS_Mobile_Orders WHERE CompanyId=? AND SiteId=? AND RequestId=?');
        $query->execute([$scope[0],$scope[1],$id]);$saved=$query->fetch(PDO::FETCH_ASSOC);$query->closeCursor();
        if($saved){
            $receipt=json_decode((string)$saved['Receipt'],true);
            if(!hash_equals((string)$saved['SellerLogin'],(string)$me['sellerLogin'])||empty($receipt['cancelled']))throw new InvalidArgumentException('This booking is already synced and cannot be cancelled here.');
        }else{
            $query=$db->prepare('SELECT COUNT(*) FROM dbo.Aquila_Sales_Order_Transactions WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=?');
            $query->execute([$scope[0],$scope[1],$id]);$posted=(int)$query->fetchColumn();$query->closeCursor();
            if($posted)throw new InvalidArgumentException('This booking is already synced and cannot be cancelled here.');
            $query=$db->prepare("SELECT COUNT(*) FROM dbo.Aquila_Coverage WHERE COMPANY_ID=? AND SITE_ID=? AND CUSTOMER_ID=? AND SELLER_ID=? AND STATUS='ACTIVE'");
            $query->execute([$scope[0],$scope[1],$customer,$me['sellerSubId']]);$covered=(int)$query->fetchColumn();$query->closeCursor();
            if(!$covered)throw new InvalidArgumentException('This store is not assigned to the selected seller.');
            $receipt=['id'=>$id,'mode'=>'book','customer'=>$customer,'cancelled'=>true];
            $query=$db->prepare("INSERT INTO dbo.DMS_Mobile_Orders(CompanyId,SiteId,RequestId,SellerLogin,CustomerId,Mode,PayloadHash,Receipt) VALUES(?,?,?,?,?,'book',?,?)");
            $query->execute([$scope[0],$scope[1],$id,$me['sellerLogin'],$customer,hash('sha256','CANCELLED:'.$id),json_encode($receipt)]);$query->closeCursor();
        }
        if($owns)$db->commit();return ['id'=>$id,'cancelled'=>true];
    }catch(Throwable $error){if($owns&&$db->inTransaction())$db->rollBack();throw $error;}
}

// Pick Orders persist grants against served items. Booking previews use ordered items;
// allocation/invoicing later creates the actual counters/grants from fulfilled quantities.
function dmsMobileApplySchemes(PDO $db,array $scope,string $id,array $schemes,bool $booking=false): float {
    $totalCents=0;$bookingDiscounts=[];
    foreach ($schemes as $scheme) {
        $moq=(int)$scheme['moq'];$lessCents=(int)round((float)$scheme['lessAmount']*100);
        if ($moq<1 || $lessCents<1) continue;
        $sql=$booking?
            'SELECT LINE_ID AS LINEID,ITEM_ID,
                COALESCE(TRY_CONVERT(decimal(18,4),CS),0)*COALESCE(TRY_CONVERT(decimal(18,4),IT_PER_CS),0)
                +COALESCE(TRY_CONVERT(decimal(18,4),SW),0)*COALESCE(TRY_CONVERT(decimal(18,4),IT_PER_SW),0)
                +COALESCE(TRY_CONVERT(decimal(18,4),IT),0) AS TOTAL_IT,
                TOTAL AS TOTAL_AMOUNT,TOTAL-COALESCE(TAX_AMOUNT,0) AS EX_VAT
             FROM dbo.Aquila_Sales_Order_Details WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=? ORDER BY LINE_ID':
            'SELECT LINEID,ITEM_ID,TOTAL_IT,TOTAL_AMOUNT,EX_VAT FROM dbo.Aquila_Invoice_lines WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=? ORDER BY LINEID';
        $query=$db->prepare($sql);
        $query->execute([$scope[0],$scope[1],$id]);$rows=[];$itemTotals=[];$quantity=0;
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $line) {
            if (!in_array(trim((string)$line['ITEM_ID']),$scheme['skus'],true)) continue;
            $items=(int)$line['TOTAL_IT'];if ($items<=0) continue;
            $rows[]=$line;$quantity+=$items;
            $sku=trim((string)$line['ITEM_ID']);$itemTotals[$sku]=($itemTotals[$sku]??0)+$items;
        }
        $query->closeCursor();
        $counter=$db->prepare('INSERT INTO dbo.Aquila_Scheme_Counter(COMPANY_ID,SITE_ID,TRANSACTION_ID,SCHEME_ID,ITEM_ID,TOTAL_IT) VALUES(?,?,?,?,?,?)');
        if (!$booking) foreach ($itemTotals as $sku=>$items) $counter->execute([$scope[0],$scope[1],$id,$scheme['code'],$sku,$items]);
        $grants=intdiv($quantity,$moq);if ($grants===0) continue;
        $granted=$grants*$moq;$discountCents=$grants*$lessCents;
        $grant=$db->prepare('INSERT INTO dbo.Aquila_Scheme_Grant_Details(COMPANY_ID,SITE_ID,TRANSACTION_ID,SCHEME_CODE,IT_GRANTED,LESS_TOTAL,AMOUNT_PER_IT,QUANTITY_GRANTED) VALUES(?,?,?,?,?,?,?,?)');
        if (!$booking) $grant->execute([$scope[0],$scope[1],$id,$scheme['code'],$granted,$discountCents/100,$discountCents/100/$granted,$granted]);
        $update=$db->prepare("UPDATE dbo.Aquila_Invoice_lines SET SCHEME_DISCOUNT=COALESCE(SCHEME_DISCOUNT,0)+?,
            SCHEME_CODE=CASE WHEN COALESCE(SCHEME_CODE,'')='' THEN ? ELSE SCHEME_CODE+', '+? END,
            TOTAL_AMOUNT=?,EX_VAT=? WHERE COMPANY_ID=? AND SITE_ID=? AND TRANSACTION_ID=? AND LINEID=?");
        $appliedItems=0;$appliedCents=0;
        foreach ($rows as $row) {
            $items=min((int)$row['TOTAL_IT'],$granted-$appliedItems);if ($items<=0) break;
            $appliedItems+=$items;
            $cents=(int)round($discountCents*$appliedItems/$granted)-$appliedCents;$appliedCents+=$cents;
            $netCents=(int)round((float)$row['TOTAL_AMOUNT']*100)-($booking?($bookingDiscounts[$row['LINEID']]??0):0);
            if ($cents>$netCents) throw new InvalidArgumentException('Scheme discount exceeds an eligible '.($booking?'booking':'invoice').' line. Review Scheme Setup.');
            $net=($netCents-$cents)/100;
            $exVat=$netCents>0?round((float)$row['EX_VAT']*($netCents-$cents)/$netCents,2):0;
            if ($booking) $bookingDiscounts[$row['LINEID']]=($bookingDiscounts[$row['LINEID']]??0)+$cents;
            else $update->execute([$cents/100,$scheme['code'],$scheme['code'],$net,$exVat,$scope[0],$scope[1],$id,$row['LINEID']]);
        }
        $totalCents+=$discountCents;
    }
    return $totalCents/100;
}
