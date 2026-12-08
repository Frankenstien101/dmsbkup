<?php
declare(strict_types=1);

// The SQL driver lives in Node. PDO subclasses let the unchanged business
// handlers retain their parameter binding, transaction and validation logic.
class AzureBackupPDO extends PDO {
    private $active = false;
    public function __construct() {}
    public function rpc(array $message): array {
        $result = json_decode(post_message_to_js(json_encode($message)), true);
        if (!is_array($result) || empty($result['ok'])) throw new RuntimeException($result['error'] ?? 'Azure SQL bridge failed.');
        return $result;
    }
    #[ReturnTypeWillChange]
    public function prepare($query, $options = []) { return new AzureBackupStatement($this, $query); }
    #[ReturnTypeWillChange]
    public function query($query, $fetchMode = null, ...$arguments) {
        $statement = $this->prepare($query); $statement->execute(); return $statement;
    }
    #[ReturnTypeWillChange]
    public function exec($statement) { return $this->rpc(['operation'=>'query','sql'=>$statement,'values'=>[]])['affected']; }
    #[ReturnTypeWillChange]
    public function beginTransaction() { $this->rpc(['operation'=>'begin']); $this->active=true; return true; }
    #[ReturnTypeWillChange]
    public function commit() { $this->rpc(['operation'=>'commit']); $this->active=false; return true; }
    #[ReturnTypeWillChange]
    public function rollBack() { $this->rpc(['operation'=>'rollback']); $this->active=false; return true; }
    #[ReturnTypeWillChange]
    public function inTransaction() { return $this->active; }
}

class AzureBackupStatement extends PDOStatement {
    private $connection;
    private $sql;
    private $rows=[];
    private $position=0;
    private $affected=0;
    public function __construct(AzureBackupPDO $connection, string $sql) { $this->connection=$connection; $this->sql=$sql; }
    #[ReturnTypeWillChange]
    public function execute($parameters = null) {
        $parameters=$parameters ?? [];
        // These identity columns are local-only. The value comes from the
        // local server's signed backup credential, never from an unsigned body.
        $sql=$this->sql;
        if (preg_match('/^\s*SELECT\s+LINEID,seller_code\s+FROM\s+dbo\.Aquila_Seller/i',$sql)) {
            $sql=preg_replace('/\bseller_code\b/','CAST(? AS varchar(4)) AS seller_code',$sql,1);
            array_unshift($parameters,$GLOBALS['backupRequest']['account']['seller_code']);
        }
        $special=backupReceiptStatement($this->connection,$this->sql,$parameters);
        $result=$special ?? $this->connection->rpc(['operation'=>'query','sql'=>$sql,'values'=>array_values($parameters)]);
        $this->rows=$result['rows'] ?? []; $this->position=0; $this->affected=$result['affected'] ?? 0; return true;
    }
    #[ReturnTypeWillChange]
    public function fetch($mode=PDO::FETCH_DEFAULT, $cursorOrientation=PDO::FETCH_ORI_NEXT, $cursorOffset=0) {
        if (!isset($this->rows[$this->position])) return false;
        $row=$this->rows[$this->position++];
        return $mode===PDO::FETCH_NUM ? array_values($row) : $row;
    }
    #[ReturnTypeWillChange]
    public function fetchAll($mode=PDO::FETCH_DEFAULT, ...$arguments) {
        $rows=array_slice($this->rows,$this->position); $this->position=count($this->rows);
        if ($mode===PDO::FETCH_COLUMN) return array_map(static function($row) use($arguments){return array_values($row)[$arguments[0]??0];},$rows);
        return $mode===PDO::FETCH_NUM ? array_map('array_values',$rows) : $rows;
    }
    #[ReturnTypeWillChange]
    public function fetchColumn($column=0) { $row=$this->fetch(PDO::FETCH_NUM); return $row===false?false:($row[$column]??false); }
    #[ReturnTypeWillChange]
    public function rowCount() { return $this->affected; }
    #[ReturnTypeWillChange]
    public function closeCursor() { $this->rows=[]; $this->position=0; return true; }
}
