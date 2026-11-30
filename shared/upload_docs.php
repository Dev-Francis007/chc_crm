<?php
// FILE: consumerhealthcarecompliance.com/workspace/shared/upload_docs.php
require_once '../config/db.php'; // Ensure this points to your active database connection

// Enable cross-origin requests from the customer dashboard
header("Access-Control-Allow-Origin: https://consumerhealthcarecompliance.com");
header("Access-Control-Allow-Methods: POST");

if ($_SERVER["REQUEST_METHOD"] == "POST" && isset($_POST['token'])) {

    $token = $_POST['token'];

    // Save files directly to the mat-upload folder on the root of consumerhealthcarecompliance.com
    $upload_dir = '../../mat-upload/';

    if (!is_dir($upload_dir)) {
        mkdir($upload_dir, 0755, true);
    }

    $id_file_path = null;
    $proofs_file_paths = [];
    $allowed_extensions = ['jpg', 'jpeg', 'png', 'webp', 'pdf'];

    $save_uploaded_file = static function (string $temporary_path, string $original_name) use ($upload_dir, $allowed_extensions): string {
        $extension = strtolower(pathinfo($original_name, PATHINFO_EXTENSION));
        if (!in_array($extension, $allowed_extensions, true)) {
            throw new RuntimeException('Only JPG, JPEG, PNG, WEBP, and PDF files are allowed.');
        }
        $safe_name = bin2hex(random_bytes(16)) . '.' . $extension;
        $destination = $upload_dir . $safe_name;
        if (!move_uploaded_file($temporary_path, $destination)) {
            throw new RuntimeException('Unable to save uploaded document.');
        }
        return $destination;
    };

    // 1. Process ID Upload
    if (isset($_FILES['id_upload']) && $_FILES['id_upload']['error'] === UPLOAD_ERR_OK) {
        try {
            $id_file_path = $save_uploaded_file($_FILES['id_upload']['tmp_name'], $_FILES['id_upload']['name']);
        } catch (RuntimeException $uploadError) {
            http_response_code(400);
            exit($uploadError->getMessage());
        }
    }

    // 2. Process Additional Proofs
    if (isset($_FILES['proofs_upload'])) {
        $total_files = count($_FILES['proofs_upload']['name']);

        for ($i = 0; $i < $total_files; $i++) {
            if ($_FILES['proofs_upload']['error'][$i] === UPLOAD_ERR_OK) {
                try {
                    $proofs_file_paths[] = $save_uploaded_file(
                        $_FILES['proofs_upload']['tmp_name'][$i],
                        $_FILES['proofs_upload']['name'][$i]
                    );
                } catch (RuntimeException $uploadError) {
                    http_response_code(400);
                    exit($uploadError->getMessage());
                }
            }
        }
    }

    // Convert paths to JSON if proofs exist
    $proofs_json = !empty($proofs_file_paths) ? json_encode($proofs_file_paths) : null;

    // 3. Update the Database (Using standard mysqli to match your existing architecture)
    try {
        $stmt = $conn->prepare("UPDATE time_data2 SET id_file_path = ?, proofs_file_path = ?, doc_status = 'under_review' WHERE upload_token = ?");
        $stmt->bind_param("sss", $id_file_path, $proofs_json, $token);
        $stmt->execute();
        $stmt->close();

        // 4. Redirect the customer back to the external domain dashboard
        header("Location: https://consumerhealthcarecompliance.com/dashboard?token=" . urlencode($token));
        exit();
    } catch (Exception $e) {
        die("Error updating documents: " . $e->getMessage());
    }
} else {
    die("Invalid request.");
}
