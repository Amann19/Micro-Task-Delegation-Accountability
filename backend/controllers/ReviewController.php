<?php
require_once __DIR__ . '/../models/Review.php';

class ReviewController {
    private $reviewModel;
    private $db;

    public function __construct($db) {
        $this->db = $db;
        $this->reviewModel = new Review($db);
    }

    public function submitReview($assignmentId, $decision) {
        if (($_SESSION['role'] ?? null) !== ROLE_MANAGER) {
            http_response_code(403);
            return ['error' => 'Forbidden: only managers can submit reviews'];
        }

        $assignmentId = (int)$assignmentId;
        if ($assignmentId <= 0) {
            http_response_code(400);
            return ['error' => 'Invalid assignment'];
        }

        // Enforce enum values
        if (!in_array($decision, [REVIEW_ACCEPTED, REVIEW_REJECTED], true)) {
            http_response_code(400);
            return ['error' => 'Invalid decision'];
        }

        // 🔒 Only completed assignments can be reviewed
        $q = "SELECT status FROM task_assignments WHERE id = :id";
        $st = $this->db->prepare($q);
        $st->bindParam(':id', $assignmentId, PDO::PARAM_INT);
        $st->execute();
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            http_response_code(404);
            return ['error' => 'Assignment not found'];
        }

        if ($row['status'] !== 'completed') {
            http_response_code(409);
            return ['error' => 'Only completed tasks can be reviewed'];
        }

        // Prevent duplicate reviews
        if ($this->reviewModel->hasReviewForAssignment($assignmentId)) {
            http_response_code(409);
            return ['error' => 'This assignment is already reviewed'];
        }

        // Create review + update assignment status (handled in Review model)
        if ($this->reviewModel->create($assignmentId, $decision)) {
            // Refresh dashboard for UI
            require_once __DIR__ . '/DashboardController.php';
            $dashboard = new DashboardController($this->db);
            return ['success' => true, 'dashboard' => $dashboard->getDashboardData()];
        }

        http_response_code(500);
        return ['error' => 'Failed to submit review'];
    }
}
