<?php
declare(strict_types=1);

// Download each mapped SKU once per pricing tier, independent of store count.
function dmsMobileProducts(PDO $db, array $scope, array $tiers, array $approvedSyncSkus=[]): array {
    if (!$tiers) return [];
    $placeholders = implode(',', array_fill(0, count($tiers), '?'));
    $mappingStatus="M.STATUS='ACTIVE'";
    if ($approvedSyncSkus) {
        $approvedMarks=implode(',',array_fill(0,count($approvedSyncSkus),'?'));
        $mappingStatus.=" OR (M.STATUS='INACTIVE' AND P.ITEMID IN ($approvedMarks))";
    }
    $query = $db->prepare("WITH Products AS (
        SELECT P.ITEM_TIER,P.ITEMID,P.DESCRIPTION,P.BRAND,P.VARIANT,P.CASE_BARCODE,P.IT_BARCODE,P.CASE_COST,P.ITEM_COST,P.ITEMS_PER_CASE,P.ITEMS_PER_SW,P.TAX,
          ROW_NUMBER() OVER(PARTITION BY P.ITEM_TIER,P.ITEMID ORDER BY P.LINEID DESC) AS RowNumber
        FROM dbo.Aquila_ProductMaster P
        WHERE P.COMPANY_ID=? AND P.ITEM_TIER IN ({$placeholders}) AND P.STATUS='ACTIVE'
          AND EXISTS (SELECT 1 FROM dbo.Aquila_SFA_Product_Mapping M
            WHERE M.COMPANY_ID=P.COMPANY_ID AND M.SITE_ID=? AND M.ITEM_ID=P.ITEMID AND ($mappingStatus))
    ) SELECT ITEM_TIER,ITEMID,DESCRIPTION,BRAND,VARIANT,CASE_BARCODE,IT_BARCODE,CASE_COST,ITEM_COST,ITEMS_PER_CASE,ITEMS_PER_SW,TAX
      FROM Products WHERE RowNumber=1 ORDER BY DESCRIPTION,ITEMID");
    $query->execute(array_merge([$scope[0]], $tiers, [$scope[1]],$approvedSyncSkus));
    $products = [];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $products[] = [
            "itemTier" => trim((string)$row["ITEM_TIER"]),
            "sku" => trim((string) $row["ITEMID"]),
            "description" => trim((string) $row["DESCRIPTION"]),
            "caseBarcode" => trim((string) ($row["CASE_BARCODE"] ?? "")),
            "itemBarcode" => trim((string) ($row["IT_BARCODE"] ?? "")),
            "brand" => trim((string) ($row["BRAND"] ?? "")),
            "variant" => trim((string) ($row["VARIANT"] ?? "")),
            "casePrice" =>
                $row["CASE_COST"] === null ? null : (float) $row["CASE_COST"],
            "itemPrice" =>
                $row["ITEM_COST"] === null ? null : (float) $row["ITEM_COST"],
            "itemsPerCase" =>
                $row["ITEMS_PER_CASE"] === null
                    ? null
                    : (float) $row["ITEMS_PER_CASE"],
            "itemsPerSw" =>
                $row["ITEMS_PER_SW"] === null
                    ? null
                    : (float) $row["ITEMS_PER_SW"],
            "taxRate" => $row["TAX"],
        ];
    }
    return $products;
}

// Explicit approvals apply to existing offline orders, never catalog downloads.
function dmsMobileApprovedSavedOrderSkus(PDO $db,array $scope,string $createdAt,array $requestedSkus): array {
    if (!$requestedSkus || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/D',$createdAt)) return [];
    if (!$db->query("SELECT OBJECT_ID('dbo.DMS_Mobile_Saved_Order_SFA_Approval','U')")->fetchColumn()) return [];
    $created=new DateTimeImmutable($createdAt);
    $day=$created->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d');
    $utc=$created->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.v');
    $marks=implode(',',array_fill(0,count($requestedSkus),'?'));
    $query=$db->prepare("SELECT ItemId FROM dbo.DMS_Mobile_Saved_Order_SFA_Approval
        WHERE CompanyId=? AND SiteId=? AND OrderDate=? AND CreatedBeforeUtc>=? AND ItemId IN ($marks)");
    $query->execute(array_merge([$scope[0],$scope[1],$day,$utc],$requestedSkus));
    $result=$query->fetchAll(PDO::FETCH_COLUMN);$query->closeCursor();
    return $result;
}

// Same local authority as Portal > Setup > SFA Product Mapping. Read-only.
function dmsMobileCatalog(
    PDO $db,
    array $scope,
    string $sellerSubId,
    string $customer,
    string $van = "",
    bool $badOrder = false,
    string $date = "",
    array $approvedSyncSkus = []
): array {
    if ($customer === "" || $sellerSubId === "") {
        throw new InvalidArgumentException("A covered store is required.");
    }
    $query = $db->prepare("SELECT C.CATEGORY,C.DISCOUNT FROM dbo.Aquila_Customers C
        WHERE C.COMPANY_ID=? AND C.SITE_ID=? AND C.STORE_CODE=?
          AND EXISTS (SELECT 1 FROM dbo.Aquila_Coverage CV WHERE CV.COMPANY_ID=C.COMPANY_ID
            AND CV.SITE_ID=C.SITE_ID AND CV.CUSTOMER_ID=C.STORE_CODE AND CV.SELLER_ID=? AND CV.STATUS='ACTIVE')");
    $query->execute([$scope[0], $scope[1], $customer, $sellerSubId]);
    $customers = $query->fetchAll(PDO::FETCH_ASSOC);
    if (
        count($customers) !== 1 ||
        trim((string) $customers[0]["CATEGORY"]) === ""
    ) {
        throw new InvalidArgumentException(
            "The store must belong to your coverage and have a configured pricing category."
        );
    }
    $tier = trim((string) $customers[0]["CATEGORY"]);
    if ($badOrder) {
        $query = $db->prepare(
            "SELECT DISTINCT CATEGORY FROM dbo.Aquila_Seller WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND SELLER_TYPE='VAN SELLER' AND STATUS='ACTIVE'"
        );
        $query->execute([$scope[0], $scope[1], $van]);
        $tiers = $query->fetchAll(PDO::FETCH_COLUMN);
        if (count($tiers) !== 1 || trim((string) $tiers[0]) === "") {
            throw new InvalidArgumentException(
                "Bad Order requires one active van pricing category."
            );
        }
        $tier = trim((string) $tiers[0]);
    }
    $discount = trim((string) ($customers[0]["DISCOUNT"] ?? ""));
    if ($discount === "") {
        $discount = "0";
    }
    if (
        !is_numeric($discount) ||
        (float) $discount < 0 ||
        (float) $discount > 100
    ) {
        throw new InvalidArgumentException("Customer discount is invalid.");
    }
    $products = dmsMobileProducts($db, $scope, [$tier],$approvedSyncSkus);
    if ($van !== "") {
        $query = $db->prepare(
            "SELECT ITEM_ID,CS,SW,IT,ITEM_PER_CASE,ITEM_PER_SW FROM dbo.Aquila_Van_Inventory WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=?"
        );
        $query->execute([$scope[0], $scope[1], $van]);
        $stock = [];
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $sku = trim((string) $row["ITEM_ID"]);
            if (!isset($stock[$sku])) {
                $stock[$sku] = 0;
            }
            if ($stock[$sku] === null) {
                continue;
            }
            if (
                !is_numeric($row["IT"]) ||
                $row["IT"] < 0 ||
                !is_numeric($row["CS"]) ||
                $row["CS"] < 0 ||
                !is_numeric($row["SW"]) ||
                $row["SW"] < 0 ||
                ($row["CS"] > 0 &&
                    (!is_numeric($row["ITEM_PER_CASE"]) ||
                        $row["ITEM_PER_CASE"] <= 0)) ||
                ($row["SW"] > 0 &&
                    (!is_numeric($row["ITEM_PER_SW"]) ||
                        $row["ITEM_PER_SW"] <= 0))
            ) {
                $stock[$sku] = null;
                continue;
            }
            $stock[$sku] +=
                (int) $row["CS"] * (int) $row["ITEM_PER_CASE"] +
                (int) $row["SW"] * (int) $row["ITEM_PER_SW"] +
                (int) $row["IT"];
        }
        foreach ($products as &$product) {
            $product["availableItems"] = array_key_exists(
                $product["sku"],
                $stock
            )
                ? $stock[$product["sku"]]
                : 0;
        }
        unset($product);
    }
    $company = $db->prepare('SELECT NAME FROM dbo.Aquila_COMPANY WHERE ID=?');
    $company->execute([$scope[0]]);
    $companyName = trim((string)$company->fetchColumn());
    $company->closeCursor();
    return [
        "companyName" => $companyName,
        "customerId" => $customer,
        "priceTier" => $tier,
        "storeDiscount" => (float) $discount,
        "products" => $products,
        "schemes" => $badOrder ? [] : dmsMobileSchemes($db, $scope, $sellerSubId, $date ?: date("Y-m-d")),
    ];
}

// Shared Product Master plus store categories; no per-store catalog requests.
function dmsMobileBookingMaster(PDO $db, array $scope, string $sellerSubId, string $warehouse, string $date, string $van = ''): array {
    $query = $db->prepare("SELECT C.STORE_CODE,C.CATEGORY,C.DISCOUNT FROM dbo.Aquila_Customers C
        WHERE C.COMPANY_ID=? AND C.SITE_ID=? AND EXISTS (
            SELECT 1 FROM dbo.Aquila_Coverage CV WHERE CV.COMPANY_ID=C.COMPANY_ID AND CV.SITE_ID=C.SITE_ID
              AND CV.CUSTOMER_ID=C.STORE_CODE AND CV.SELLER_ID=? AND CV.STATUS='ACTIVE'
              AND UPPER(LTRIM(RTRIM(CV.CUSTOMER_ID))) NOT LIKE 'VSB%')");
    $query->execute([$scope[0], $scope[1], $sellerSubId]);
    $stores = []; $tiers = [];
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $category = trim((string)$row['CATEGORY']);
        $discount = trim((string)$row['DISCOUNT']);
        $stores[] = ['storeCode'=>trim((string)$row['STORE_CODE']), 'category'=>$category,
            'discount'=>$discount === '' ? 0 : (is_numeric($discount) ? (float)$discount : null)];
        if ($category !== '') $tiers[$category] = $category;
    }
    $query->closeCursor();
    $vanTier = null;
    if ($van !== '') {
        $query = $db->prepare("SELECT DISTINCT CATEGORY FROM dbo.Aquila_Seller
            WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_ID=? AND SELLER_TYPE='VAN SELLER' AND STATUS='ACTIVE'");
        $query->execute([$scope[0],$scope[1],$van]);
        $categories = $query->fetchAll(PDO::FETCH_COLUMN); $query->closeCursor();
        if (count($categories) === 1 && trim((string)$categories[0]) !== '') {
            $vanTier = trim((string)$categories[0]); $tiers[$vanTier] = $vanTier;
        }
    }
    $catalog = dmsMobileBookingStock($db, $scope, $warehouse,
        ['products'=>dmsMobileProducts($db, $scope, array_values($tiers))]);
    $company = $db->prepare('SELECT NAME FROM dbo.Aquila_COMPANY WHERE ID=?');
    $company->execute([$scope[0]]);
    $catalog['companyName'] = trim((string)$company->fetchColumn());
    $company->closeCursor();
    $catalog['schemes'] = dmsMobileSchemes($db, $scope, $sellerSubId, $date);
    $catalog['stores'] = $stores;
    $catalog['vanPriceTier'] = $vanTier;
    return $catalog;
}

// Booking stock is informational: read the exact default warehouse/sub-warehouse.
// Missing configuration stays unknown and never falls back to the van balance.
function dmsMobileBookingStock(PDO $db,array $scope,string $defaultWarehouse,array $catalog): array {
    $catalog['stockSource']='Aquila_Inventory_Master';$catalog['warehouse']=null;
    foreach ($catalog['products'] as &$product) {$product['availableItems']=null;$product['warehouseStock']=null;}
    unset($product);
    if (trim($defaultWarehouse)==='') return $catalog;
    $query=$db->prepare('SELECT WAREHOUSE_ID,WAREHOUSE_CODE,SUB_WAREHOUSE FROM dbo.Aquila_Warehouse WHERE COMPANY_ID=? AND SITE_ID=? AND WAREHOUSE_ID=?');
    $query->execute([$scope[0],$scope[1],$defaultWarehouse]);$warehouses=$query->fetchAll(PDO::FETCH_ASSOC);$query->closeCursor();
    if (count($warehouses)!==1) return $catalog;
    $warehouse=$warehouses[0];
    $catalog['warehouse']=['id'=>(string)$warehouse['WAREHOUSE_ID'],'code'=>(string)$warehouse['WAREHOUSE_CODE'],'subWarehouse'=>(string)$warehouse['SUB_WAREHOUSE']];
    $query=$db->prepare('SELECT ITEM_ID,CS,SW,IT FROM dbo.Aquila_Inventory_Master
        WHERE COMPANY_ID=? AND SITE_ID=? AND WAREHOUSE_ID=? AND WAREHOUSE_CODE=? AND WAREHOUSE_SUB_WAREHOUSE=?');
    $query->execute([$scope[0],$scope[1],$warehouse['WAREHOUSE_ID'],$warehouse['WAREHOUSE_CODE'],$warehouse['SUB_WAREHOUSE']]);
    $stock=[];
    while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
        $sku=trim((string)$row['ITEM_ID']);
        if (!array_key_exists($sku,$stock)) $stock[$sku]=['CS'=>0.0,'SW'=>0.0,'IT'=>0.0];
        foreach (['CS','SW','IT'] as $unit) {
            if ($stock[$sku][$unit]===null) continue;
            if (!is_numeric($row[$unit]) || !is_finite((float)$row[$unit])) {$stock[$sku][$unit]=null;continue;}
            $stock[$sku][$unit]+=(float)$row[$unit];
        }
    }
    $query->closeCursor();
    foreach ($catalog['products'] as &$product) {
        $quantities=$stock[$product['sku']]??['CS'=>0.0,'SW'=>0.0,'IT'=>0.0];
        $product['warehouseStock']=$quantities;
        // The stock filter is only a convenience; booking never validates against it.
        $known=!in_array(null,$quantities,true);
        $case=$product['itemsPerCase'];$sw=$product['itemsPerSw'];
        if (($quantities['CS']!=0 && (!is_numeric($case) || $case<=0)) || ($quantities['SW']!=0 && (!is_numeric($sw) || $sw<=0))) $known=false;
        $product['availableItems']=$known?$quantities['CS']*(float)$case+$quantities['SW']*(float)$sw+$quantities['IT']:null;
    }
    unset($product);return $catalog;
}

// SFA eligibility comes from Scheme Setup, scoped to this seller group and business date.
function dmsMobileSchemes(PDO $db,array $scope,string $sellerSubId,string $date): array {
    $query=$db->prepare("SELECT DISTINCT LTRIM(RTRIM(SELLER_GROUP)) FROM dbo.Aquila_Seller
        WHERE COMPANY_ID=? AND SITE_ID=? AND SELLER_SUB_ID=? AND STATUS='ACTIVE'
          AND NULLIF(LTRIM(RTRIM(SELLER_GROUP)),'') IS NOT NULL");
    $query->execute([$scope[0],$scope[1],$sellerSubId]);$groups=$query->fetchAll(PDO::FETCH_COLUMN);$query->closeCursor();
    if (count($groups)!==1) return [];
    $query=$db->prepare("SELECT t.LINEID,t.SCHEME_CODE,t.SCHEME_DESCRIPTION,t.IT_MOQ,t.LESS_AMOUNT,t.START_DATE,t.END_DATE,d.PARENT_SKU
        FROM dbo.Aquila_Scheme_Transaction t JOIN dbo.Aquila_Scheme_Details d
          ON d.COMPANY_ID=t.COMPANY_ID AND d.SITE_ID=t.SITE_ID AND d.SCHEME_CODE=t.SCHEME_CODE AND d.SELLER_GROUP=t.SELLER_GROUP
        WHERE t.COMPANY_ID=? AND t.SITE_ID=? AND t.SELLER_GROUP=? AND t.STATUS='1' AND t.IS_SFA_APPLIED='1'
          AND d.STATUS='1' AND CAST(? AS date) BETWEEN t.START_DATE AND t.END_DATE
        ORDER BY t.IT_MOQ DESC,t.LINEID DESC,d.PARENT_SKU");
    $query->execute([$scope[0],$scope[1],$groups[0],$date]);$schemes=[];
    while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
        $code=trim((string)$row['SCHEME_CODE']);
        if (!isset($schemes[$code])) $schemes[$code]=['code'=>$code,'description'=>trim((string)$row['SCHEME_DESCRIPTION']),
            'moq'=>(int)$row['IT_MOQ'],'lessAmount'=>(float)$row['LESS_AMOUNT'],
            'startDate'=>substr((string)$row['START_DATE'],0,10),'endDate'=>substr((string)$row['END_DATE'],0,10),'skus'=>[],'sourceId'=>(string)$row['LINEID']];
        // Match the portal's highest-MOQ terms when duplicate scheme headers exist.
        if ($schemes[$code]['sourceId']===(string)$row['LINEID']) $schemes[$code]['skus'][]=trim((string)$row['PARENT_SKU']);
    }
    $query->closeCursor();
    foreach ($schemes as &$scheme) {$scheme['skus']=array_values(array_unique($scheme['skus']));unset($scheme['sourceId']);}
    unset($scheme);return array_values($schemes);
}
