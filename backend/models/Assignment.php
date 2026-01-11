<?php
require_once __DIR__ . '/../config/database.php';

class Assignment {
    private $conn;
    private $table_name = "task_assignments";

    public function __construct($db) {
        $this->conn = $db;
    }

    /**
     * Low-level insert used by admin flows
     */
    public function assign($task_id, $user_id) {
        $query = "INSERT INTO " . $this->table_name . " 
                  (task_id, user_id, status, started_at) 
                  VALUES (:task_id, :user_id, 'active', NULL)";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':task_id', $task_id);
        $stmt->bindParam(':user_id', $user_id);

        try {
            return $stmt->execute();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Member claim flow
     */
    public function claim($task_id, $user_id) {
        $task_id = (int)$task_id;
        $user_id = (int)$user_id;
        if ($task_id <= 0 || $user_id <= 0) {
            return false;
        }

        try {
            $this->conn->beginTransaction();

            // Lock task row
            $taskStmt = $this->conn->prepare("SELECT expiry_at FROM tasks WHERE task_id = :task_id FOR UPDATE");
            $taskStmt->bindParam(':task_id', $task_id, PDO::PARAM_INT);
            $taskStmt->execute();
            $task = $taskStmt->fetch(PDO::FETCH_ASSOC);
            if (!$task) {
                $this->conn->rollBack();
                return false;
            }

            // Check expiry
            if (!empty($task['expiry_at']) && strtotime($task['expiry_at']) <= time()) {
                $this->conn->rollBack();
                return 'expired';
            }

            /**
             * 🔥 THE FIX
             * Block only if:
             *  - someone is actively working
             *  - OR task is submitted and waiting for review
             */
            $check = $this->conn->prepare("
                SELECT a.id
                FROM task_assignments a
                LEFT JOIN task_reviews r ON a.id = r.assignment_id
                WHERE a.task_id = :task_id
                AND (
                      a.status = 'active'
                   OR (a.status = 'completed' AND r.review_id IS NULL)
                )
                LIMIT 1
                FOR UPDATE
            ");
            $check->bindParam(':task_id', $task_id, PDO::PARAM_INT);
            $check->execute();

            if ($check->fetch(PDO::FETCH_ASSOC)) {
                $this->conn->rollBack();
                return 'already_assigned';
            }

            // Create new assignment
            $insert = $this->conn->prepare(
                "INSERT INTO " . $this->table_name . " 
                 (task_id, user_id, status, started_at) 
                 VALUES (:task_id, :user_id, 'active', NULL)"
            );
            $insert->bindParam(':task_id', $task_id, PDO::PARAM_INT);
            $insert->bindParam(':user_id', $user_id, PDO::PARAM_INT);

            if (!$insert->execute()) {
                $this->conn->rollBack();
                return false;
            }

            $this->conn->commit();
            return true;

        } catch (PDOException $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }

            // Duplicate active assignment under race condition
            if (($e->getCode() ?? '') === '23000') {
                return 'already_assigned';
            }

            return false;
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            return false;
        }
    }

    public function start($assignment_id) {
        $query = "UPDATE " . $this->table_name . " a
                  JOIN tasks t ON a.task_id = t.task_id
                  SET a.started_at = NOW()
                  WHERE a.id = :id
                    AND a.status = 'active'
                    AND a.started_at IS NULL
                    AND t.expiry_at > NOW()";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
        $stmt->execute();
        return (int)$stmt->rowCount() > 0;
    }

    public function getById($assignment_id) {
        $query = "SELECT a.*, t.expiry_at
                  FROM " . $this->table_name . " a
                  JOIN tasks t ON a.task_id = t.task_id
                  WHERE a.id = :id
                  LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function complete($assignment_id, $completion_comment = null, $proof_path = null) {
        $query = "UPDATE " . $this->table_name . " a
                  JOIN tasks t ON a.task_id = t.task_id
                  SET a.status = 'completed',
                      a.completed_at = NOW(),
                      a.completion_comment = :comment,
                      a.proof_path = :proof
                  WHERE a.id = :id
                    AND a.status = 'active'
                    AND t.expiry_at > NOW()";

        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
        $stmt->bindParam(':comment', $completion_comment);
        $stmt->bindParam(':proof', $proof_path);
        $stmt->execute();
        return (int)$stmt->rowCount() > 0;
    }

    public function expireOverdue() {
        $query = "UPDATE " . $this->table_name . " a
                  JOIN tasks t ON a.task_id = t.task_id
                  SET a.status = 'expired'
                  WHERE a.status = 'active' AND t.expiry_at < NOW()";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return (int)$stmt->rowCount();
    }
}
