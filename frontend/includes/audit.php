<?php
// Adds one row to the Audit_Log table: who did what, to which record, and how it went.
// If logging itself fails, the page carries on (a logging problem must not stop a doctor's work).
//
// Example:  audit_log($db, 'add_patient', 'patient', $newId);
//           audit_log($db, 'login', 'user', null, 'failure');
function audit_log(PDO $db, string $action, string $entityType, $entityId = null, string $outcome = 'success'): void
{
    if (!in_array($outcome, ['success', 'failure', 'denied'], true)) {
        $outcome = 'failure';
    }
    try {
        $stmt = $db->prepare('INSERT INTO Audit_Log (Actor_User_ID, Actor_Username, Action_Type, Entity_Type, Entity_ID, Outcome)
            VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            isset($_SESSION['username']) ? substr((string) $_SESSION['username'], 0, 50) : null,
            substr($action, 0, 60),
            substr($entityType, 0, 40),
            $entityId === null ? null : substr((string) $entityId, 0, 64),
            $outcome,
        ]);
    } catch (Throwable $e) {
        error_log('Audit log failed: ' . $e->getMessage());
    }
}
