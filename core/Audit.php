<?php
class Audit
{
    public static function log($actionType, $tableName, $recordId = null, $oldValues = null, $newValues = null)
    {
        try {
            $db = Database::getInstance();
            $userId = Session::getUserId() ?? null;
            $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

            $db->insert(
                "INSERT INTO AuditLog (UserID, ActionType, TableName, RecordID, OldValues, NewValues, IPAddress, ActionDateTime)
                 VALUES (:uid, :action, :tbl, :rid, :old, :new, :ip, NOW())",
                [
                    'uid'    => $userId,
                    'action' => $actionType,
                    'tbl'    => $tableName,
                    'rid'    => $recordId,
                    'old'    => $oldValues,
                    'new'    => $newValues,
                    'ip'     => $ipAddress,
                ]
            );
        } catch (\Exception $e) {
            error_log('Audit log failed: ' . $e->getMessage());
        }
    }
}
