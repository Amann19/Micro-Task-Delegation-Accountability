<?php
require_once __DIR__ . '/../config/database.php';

class Review {
    private $conn;
    private $table_name = "task_reviews";

    public function __construct($db) {
        $this->conn = $db;
    }

    public function hasReviewForAssignment($assignment_id) {
        $query = "SELECT review_id FROM " . $this->table_name . " WHERE assignment_id = :id LIMIT 1";
        $stmt = $this->conn->prepare($query);
        $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
        $stmt->execute();
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    }

    /**
     * Create review and update assignment state properly
     */
    public function create($assignment_id, $decision) {
        // Prevent duplicate reviews
        if ($this->hasReviewForAssignment((int)$assignment_id)) {
            return false;
        }

        try {
            // Start transaction to keep data consistent
            $this->conn->beginTransaction();

            // 1️⃣ Insert review
            $query = "INSERT INTO " . $this->table_name . " (assignment_id, decision) 
                      VALUES (:id, :decision)";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(':id', $assignment_id, PDO::PARAM_INT);
            $stmt->bindParam(':decision', $decision);
            $stmt->execute();

            // 2️⃣ Update assignment status based on decision
            if ($decision === 'rejected') {
                $status = 'rejected';   // 🔓 This allows the task to be re-claimed
            } else {
                $status = 'approved';   // ✔ Final state
            }

            $update = "UPDATE task_assignments 
                       SET status = :status 
                       WHERE id = :aid";
            $stmt2 = $this->conn->prepare($update);
            $stmt2->bindParam(':status', $status);
            $stmt2->bindParam(':aid', $assignment_id, PDO::PARAM_INT);
            $stmt2->execute();

            // Commit everything
            $this->conn->commit();
            return true;

        } catch (Exception $e) {
            $this->conn->rollBack();
            return false;
        }
    }

    /**
     * Get assignments waiting for manager review
     */
    public function getPendingReviews() {
        $query = "SELECT a.*, t.title, u.name as assignee_name 
                  FROM task_assignments a
                  JOIN tasks t ON a.task_id = t.task_id
                  JOIN users u ON a.user_id = u.user_id
                  LEFT JOIN task_reviews r ON a.id = r.assignment_id
                  WHERE a.status = 'completed' AND r.review_id IS NULL";

        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
