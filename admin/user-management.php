<?php
define('UBMS_USER_MANAGEMENT_PAGE', true);

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';

ubms_require_authenticated('../index.php');

require_once __DIR__ . '/../database/db-config.php';

try {
    ubms_require_role($conn, 'admin', '../index.php');
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to verify user-management access. Please try again later.');
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$adminId = (int) $_SESSION['user_id'];
$adminName = $_SESSION['user_name'] ?? 'Admin';

$userRoles = [
    'admin' => 'Admin',
    'user' => 'User',
    'department_head' => 'Department Head',
    'budget_officer' => 'Budget Officer',
    'reviewer' => 'Reviewer'
];
$userStatuses = [
    'active' => 'Active',
    'inactive' => 'Inactive',
    'suspended' => 'Suspended'
];
$departmentStatuses = [
    'active' => 'Active',
    'inactive' => 'Inactive'
];

function userManagementEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function userManagementValidatedId($value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    $validated = filter_var((string) $value, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1]
    ]);

    return $validated === false ? null : (int) $validated;
}

function userManagementAudit(
    PDO $conn,
    int $adminId,
    int $targetUserId,
    string $actionType,
    string $description
): void {
    userManagementAuditRecord(
        $conn,
        $adminId,
        'users',
        $targetUserId,
        $actionType,
        $description
    );
}

function userManagementAuditRecord(
    PDO $conn,
    int $adminId,
    string $tableName,
    int $recordId,
    string $actionType,
    string $description
): void {
    $ipAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    if (!is_string($ipAddress) || filter_var($ipAddress, FILTER_VALIDATE_IP) === false) {
        $ipAddress = null;
    }

    $audit = $conn->prepare(
        'INSERT INTO audit_logs
            (user_id, action_type, table_name, record_id, action_description, ip_address, created_at)
         VALUES
            (:user_id, :action_type, :table_name, :record_id, :action_description, :ip_address, NOW())'
    );
    $audit->execute([
        'user_id' => $adminId,
        'action_type' => $actionType,
        'table_name' => $tableName,
        'record_id' => $recordId,
        'action_description' => $description,
        'ip_address' => $ipAddress
    ]);
}

function userManagementRedirect(string $tab): void
{
    header('Location: user-management.php?tab=' . rawurlencode($tab));
    exit;
}

function userManagementOptionalId($value, string $fieldName, array &$errors): ?int
{
    if (!is_string($value) && !is_int($value)) {
        $errors[] = 'The selected ' . $fieldName . ' is invalid.';
        return null;
    }
    if ((string) $value === '') {
        return null;
    }
    $id = userManagementValidatedId($value);
    if ($id === null) {
        $errors[] = 'The selected ' . $fieldName . ' is invalid.';
    }
    return $id;
}

function userManagementPreview(string $value, int $limit = 88): string
{
    if (preg_match('/^.{0,' . $limit . '}/us', $value, $matches) !== 1) {
        return '';
    }

    return $matches[0];
}

function userManagementPreviewIsTruncated(string $value, int $limit = 88): bool
{
    return preg_match('/^.{'. ($limit + 1) . '}/us', $value) === 1;
}

function userManagementEnsureActiveAdminRemains(PDO $conn): bool
{
    $activeAdmins = $conn->query(
        "SELECT user_id
         FROM users
         WHERE user_role = 'admin'
           AND user_status = 'active'
         FOR UPDATE"
    )->fetchAll(PDO::FETCH_COLUMN);

    return count($activeAdmins) > 1;
}

$pageError = '';
$formErrors = [];
$submittedEdit = null;
$submittedUser = null;
$submittedDepartment = null;
$departmentErrors = [];
$activeTab = isset($_GET['tab']) && $_GET['tab'] === 'departments' ? 'departments' : 'users';
$flashMessage = $_SESSION['user_management_flash'] ?? null;
unset($_SESSION['user_management_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? null;
    if (!is_string($submittedToken) || !hash_equals($csrfToken, $submittedToken)) {
        http_response_code(403);
        exit('Invalid request. Please try again.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save_user' || $action === 'add_user') {
        $isCreate = $action === 'add_user';
        $activeTab = 'users';
        $targetUserId = $isCreate ? null : userManagementValidatedId($_POST['user_id'] ?? null);
        $rawName = $_POST['user_name'] ?? null;
        $rawEmail = $_POST['user_email'] ?? null;
        $rawRole = $_POST['user_role'] ?? null;
        $rawDepartmentId = $_POST['department_id'] ?? '';
        $rawCategoryId = $_POST['category_id'] ?? '';
        $password = is_string($_POST['temporary_password'] ?? null)
            ? $_POST['temporary_password']
            : '';
        $confirmPassword = is_string($_POST['confirm_password'] ?? null)
            ? $_POST['confirm_password']
            : '';

        $userName = is_string($rawName)
            ? (preg_replace('/\s+/u', ' ', trim($rawName)) ?? trim($rawName))
            : '';
        $userEmail = is_string($rawEmail) ? trim($rawEmail) : '';
        $role = is_string($rawRole) ? $rawRole : '';
        $submittedValues = [
            'user_id' => (string) ($targetUserId ?? ''),
            'user_name' => $userName,
            'user_email' => $userEmail,
            'user_role' => $role,
            'department_id' => is_string($rawDepartmentId) || is_int($rawDepartmentId)
                ? (string) $rawDepartmentId
                : '',
            'category_id' => is_string($rawCategoryId) || is_int($rawCategoryId)
                ? (string) $rawCategoryId
                : '',
            'department_status' => is_string($_POST['current_department_status'] ?? null)
                ? $_POST['current_department_status']
                : '',
            'category_status' => is_string($_POST['current_category_status'] ?? null)
                ? $_POST['current_category_status']
                : '',
            'temporary_password' => '',
            'confirm_password' => ''
        ];
        if ($isCreate) {
            $submittedUser = $submittedValues;
        } else {
            $submittedEdit = $submittedValues;
        }

        if (!$isCreate && $targetUserId === null) {
            $formErrors[] = 'The selected user is invalid.';
        }
        $nameLength = preg_match_all('/./us', $userName);
        if ($userName === '' || $nameLength === false || $nameLength < 2 || $nameLength > 150) {
            $formErrors[] = 'Enter a user name between 2 and 150 characters.';
        }
        if (
            $userEmail === '' ||
            strlen($userEmail) > 190 ||
            !filter_var($userEmail, FILTER_VALIDATE_EMAIL)
        ) {
            $formErrors[] = 'Enter a valid email address (maximum 190 characters).';
        }
        if (!array_key_exists($role, $userRoles)) {
            $formErrors[] = 'Select one of the supported user roles.';
        }
        if ($isCreate) {
            $passwordLength = preg_match_all('/./us', $password);
            if ($passwordLength === false || $passwordLength < 8 || strlen($password) > 72) {
                $formErrors[] = 'Use a temporary password between 8 characters and 72 bytes.';
            } elseif (
                preg_match('/\p{L}/u', $password) !== 1 ||
                preg_match('/[0-9]/', $password) !== 1
            ) {
                $formErrors[] = 'The temporary password must include at least one letter and one number.';
            }
            if ($confirmPassword === '' || $password !== $confirmPassword) {
                $formErrors[] = 'Confirm the temporary password exactly.';
            }
        }

        $departmentId = userManagementOptionalId($rawDepartmentId, 'department', $formErrors);
        $categoryId = userManagementOptionalId($rawCategoryId, 'category', $formErrors);

        if (!$formErrors) {
            try {
                $conn->beginTransaction();
                $existingUser = null;
                if (!$isCreate) {
                    $existingQuery = $conn->prepare(
                        'SELECT user_id, user_role, user_status, department_id, category_id
                         FROM users
                         WHERE user_id = :user_id
                         FOR UPDATE'
                    );
                    $existingQuery->execute(['user_id' => $targetUserId]);
                    $existingUser = $existingQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$existingUser) {
                        $formErrors[] = 'The selected user no longer exists.';
                    }
                }

                if ($existingUser && $targetUserId === $adminId && $role !== 'admin') {
                    $formErrors[] = 'You cannot change your own administrator role.';
                }

                if (
                    $existingUser &&
                    $existingUser['user_role'] === 'admin' &&
                    $existingUser['user_status'] === 'active' &&
                    $role !== 'admin' &&
                    !userManagementEnsureActiveAdminRemains($conn)
                ) {
                    $formErrors[] = 'The last active administrator cannot be demoted.';
                }

                if (
                    $existingUser &&
                    $existingUser['user_role'] === 'department_head' &&
                    $role !== 'department_head'
                ) {
                    $headCheck = $conn->prepare(
                        'SELECT department_id FROM departments WHERE department_head_id = :user_id LIMIT 1'
                    );
                    $headCheck->execute(['user_id' => $targetUserId]);
                    if ($headCheck->fetchColumn() !== false) {
                        $formErrors[] = 'Unassign this user as department head before changing their role.';
                    }
                }

                if ($departmentId !== null) {
                    $departmentCheck = $conn->prepare(
                        'SELECT department_status FROM departments WHERE department_id = :id LIMIT 1'
                    );
                    $departmentCheck->execute(['id' => $departmentId]);
                    $departmentStatus = $departmentCheck->fetchColumn();
                    if ($departmentStatus === false) {
                        $formErrors[] = 'The selected department does not exist.';
                    } elseif (
                        $departmentStatus !== 'active' &&
                        (!$existingUser || (int) $existingUser['department_id'] !== $departmentId)
                    ) {
                        $formErrors[] = 'Inactive departments cannot be assigned to a user.';
                    }
                }

                if ($categoryId !== null) {
                    $categoryCheck = $conn->prepare(
                        'SELECT category_status FROM categories WHERE category_id = :id LIMIT 1'
                    );
                    $categoryCheck->execute(['id' => $categoryId]);
                    $categoryStatus = $categoryCheck->fetchColumn();
                    if ($categoryStatus === false) {
                        $formErrors[] = 'The selected category does not exist.';
                    } elseif (
                        $categoryStatus !== 'active' &&
                        (!$existingUser || (int) $existingUser['category_id'] !== $categoryId)
                    ) {
                        $formErrors[] = 'Inactive categories cannot be assigned to a user.';
                    }
                }

                $duplicateSql = 'SELECT user_id FROM users WHERE user_email = :email';
                $duplicateParams = ['email' => $userEmail];
                if (!$isCreate) {
                    $duplicateSql .= ' AND user_id <> :user_id';
                    $duplicateParams['user_id'] = $targetUserId;
                }
                $duplicateEmail = $conn->prepare($duplicateSql . ' LIMIT 1');
                $duplicateEmail->execute($duplicateParams);
                if ($duplicateEmail->fetchColumn() !== false) {
                    $formErrors[] = 'Another account already uses this email address.';
                }

                if (!$formErrors && $isCreate) {
                    $insertUser = $conn->prepare(
                        'INSERT INTO users
                            (user_name, user_email, user_password, user_role, department_id,
                             category_id, user_status, created_at, updated_at)
                         VALUES
                            (:user_name, :user_email, :user_password, :user_role, :department_id,
                             :category_id, \'active\', NOW(), NOW())'
                    );
                    $insertUser->execute([
                        'user_name' => $userName,
                        'user_email' => $userEmail,
                        'user_password' => password_hash($password, PASSWORD_DEFAULT),
                        'user_role' => $role,
                        'department_id' => $departmentId,
                        'category_id' => $categoryId
                    ]);
                    $targetUserId = (int) $conn->lastInsertId();
                    userManagementAudit(
                        $conn,
                        $adminId,
                        $targetUserId,
                        'user_created',
                        'Created user account #' . $targetUserId . '.'
                    );
                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => 'User account created successfully.'
                    ];
                    userManagementRedirect('users');
                } elseif (!$formErrors && $existingUser) {
                    $beforeQuery = $conn->prepare(
                        'SELECT user_name, user_email, user_role, department_id, category_id
                         FROM users
                         WHERE user_id = :user_id
                         LIMIT 1'
                    );
                    $beforeQuery->execute(['user_id' => $targetUserId]);
                    $before = $beforeQuery->fetch(PDO::FETCH_ASSOC);

                    $updateUser = $conn->prepare(
                        'UPDATE users
                         SET user_name = :user_name,
                             user_email = :user_email,
                             user_role = :user_role,
                             department_id = :department_id,
                             category_id = :category_id,
                             updated_at = NOW()
                         WHERE user_id = :user_id'
                    );
                    $updateUser->execute([
                        'user_name' => $userName,
                        'user_email' => $userEmail,
                        'user_role' => $role,
                        'department_id' => $departmentId,
                        'category_id' => $categoryId,
                        'user_id' => $targetUserId
                    ]);

                    $roleChanged = $before['user_role'] !== $role;
                    $detailsChanged =
                        $before['user_name'] !== $userName ||
                        $before['user_email'] !== $userEmail ||
                        (string) ($before['department_id'] ?? '') !== (string) ($departmentId ?? '') ||
                        (string) ($before['category_id'] ?? '') !== (string) ($categoryId ?? '');

                    if ($detailsChanged) {
                        userManagementAudit(
                            $conn,
                            $adminId,
                            $targetUserId,
                            'user_details_updated',
                            'Updated account details for user #' . $targetUserId . '.'
                        );
                    }
                    if ($roleChanged) {
                        userManagementAudit(
                            $conn,
                            $adminId,
                            $targetUserId,
                            'user_role_changed',
                            'Changed role for user #' . $targetUserId . ' from ' .
                                ($userRoles[$before['user_role']] ?? $before['user_role']) . ' to ' .
                                $userRoles[$role] . '.'
                        );
                    }

                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => $isCreate
                            ? 'User account created successfully.'
                            : 'User details saved successfully.'
                    ];
                    userManagementRedirect('users');
                }

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
            } catch (PDOException $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log($e->getMessage());
                $formErrors[] = $e->getCode() === '23000'
                    ? 'This email address is already in use or the selected relationship is no longer valid.'
                    : 'Unable to save user details. Please try again.';
                if ($isCreate) {
                    $submittedUser = $submittedValues;
                }
            }
        }
    } elseif ($action === 'change_status') {
        $targetUserId = userManagementValidatedId($_POST['user_id'] ?? null);
        $newStatus = $_POST['user_status'] ?? null;

        if ($targetUserId === null || !is_string($newStatus) || !array_key_exists($newStatus, $userStatuses)) {
            $pageError = 'The selected user or account status is invalid.';
        } else {
            try {
                $conn->beginTransaction();
                $existingQuery = $conn->prepare(
                    'SELECT user_id, user_role, user_status
                     FROM users
                     WHERE user_id = :user_id
                     FOR UPDATE'
                );
                $existingQuery->execute(['user_id' => $targetUserId]);
                $existingUser = $existingQuery->fetch(PDO::FETCH_ASSOC);
                $isAssignedDepartmentHead = false;
                if (
                    $existingUser &&
                    $existingUser['user_role'] === 'department_head' &&
                    $newStatus !== 'active'
                ) {
                    $headCheck = $conn->prepare(
                        'SELECT department_id FROM departments WHERE department_head_id = :user_id LIMIT 1'
                    );
                    $headCheck->execute(['user_id' => $targetUserId]);
                    $isAssignedDepartmentHead = $headCheck->fetchColumn() !== false;
                }

                if (!$existingUser) {
                    $pageError = 'The selected user no longer exists.';
                } elseif ($targetUserId === $adminId && $newStatus !== 'active') {
                    $pageError = 'You cannot deactivate or suspend your own account.';
                } elseif (
                    $existingUser['user_role'] === 'admin' &&
                    $existingUser['user_status'] === 'active' &&
                    $newStatus !== 'active' &&
                    !userManagementEnsureActiveAdminRemains($conn)
                ) {
                    $pageError = 'The last active administrator cannot be deactivated or suspended.';
                } elseif (
                    $isAssignedDepartmentHead
                ) {
                    $pageError = 'Unassign this user as department head before changing their account status.';
                } elseif ($existingUser['user_status'] !== $newStatus) {
                    $updateStatus = $conn->prepare(
                        'UPDATE users
                         SET user_status = :user_status,
                             updated_at = NOW()
                         WHERE user_id = :user_id'
                    );
                    $updateStatus->execute([
                        'user_status' => $newStatus,
                        'user_id' => $targetUserId
                    ]);

                    $actionTypes = [
                        'active' => 'user_account_activated',
                        'inactive' => 'user_account_deactivated',
                        'suspended' => 'user_account_suspended'
                    ];
                    userManagementAudit(
                        $conn,
                        $adminId,
                        $targetUserId,
                        $actionTypes[$newStatus],
                        'Changed account status for user #' . $targetUserId . ' to ' .
                            $userStatuses[$newStatus] . '.'
                    );
                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => 'Account status updated successfully.'
                    ];
                    userManagementRedirect('users');
                } else {
                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => 'The account already has that status.'
                    ];
                    userManagementRedirect('users');
                }

                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
            } catch (PDOException $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log($e->getMessage());
                $pageError = 'Unable to update account status. Please try again.';
            }
        }
    } elseif ($action === 'save_department') {
        $activeTab = 'departments';
        $rawDepartmentId = $_POST['department_id'] ?? '';
        $departmentId = null;
        if (!is_string($rawDepartmentId) && !is_int($rawDepartmentId)) {
            $departmentErrors[] = 'The selected department is invalid.';
        } elseif ((string) $rawDepartmentId !== '') {
            $departmentId = userManagementValidatedId($rawDepartmentId);
            if ($departmentId === null) {
                $departmentErrors[] = 'The selected department is invalid.';
            }
        }
        $rawName = $_POST['department_name'] ?? null;
        $rawCode = $_POST['department_code'] ?? null;
        $rawDescription = $_POST['department_description'] ?? '';
        $rawHeadId = $_POST['department_head_id'] ?? '';
        $rawStatus = $_POST['department_status'] ?? 'active';
        $departmentName = is_string($rawName)
            ? (preg_replace('/\s+/u', ' ', trim($rawName)) ?? trim($rawName))
            : '';
        $departmentCode = is_string($rawCode) ? strtoupper(trim($rawCode)) : '';
        $departmentDescription = is_string($rawDescription) ? trim($rawDescription) : '';
        $departmentStatus = is_string($rawStatus) ? $rawStatus : '';
        $submittedDepartment = [
            'department_id' => (string) ($departmentId ?? ''),
            'department_name' => $departmentName,
            'department_code' => $departmentCode,
            'department_description' => $departmentDescription,
            'department_head_id' => is_string($rawHeadId) || is_int($rawHeadId)
                ? (string) $rawHeadId
                : '',
            'department_status' => $departmentStatus
        ];

        $nameLength = preg_match_all('/./us', $departmentName);
        if ($departmentName === '' || $nameLength === false || $nameLength > 150) {
            $departmentErrors[] = 'Enter a department name between 1 and 150 characters.';
        }
        if ($departmentCode === '' || strlen($departmentCode) > 30) {
            $departmentErrors[] = 'Enter a department code between 1 and 30 characters.';
        }
        if (strlen($departmentDescription) > 65535) {
            $departmentErrors[] = 'Department description is too long.';
        }
        if (!array_key_exists($departmentStatus, $departmentStatuses)) {
            $departmentErrors[] = 'Select a valid department status.';
        }
        $departmentHeadId = userManagementOptionalId($rawHeadId, 'department head', $departmentErrors);

        if (!$departmentErrors) {
            try {
                $conn->beginTransaction();
                $existingDepartment = null;
                if ($departmentId !== null) {
                    $existingQuery = $conn->prepare(
                        'SELECT department_id, department_name, department_code, department_description,
                                department_head_id, department_status
                         FROM departments
                         WHERE department_id = :department_id
                         FOR UPDATE'
                    );
                    $existingQuery->execute(['department_id' => $departmentId]);
                    $existingDepartment = $existingQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$existingDepartment) {
                        $departmentErrors[] = 'The selected department no longer exists.';
                    }
                }

                if ($departmentHeadId !== null) {
                    $headQuery = $conn->prepare(
                        'SELECT user_id, user_name, user_role, user_status
                         FROM users
                         WHERE user_id = :user_id
                         FOR UPDATE'
                    );
                    $headQuery->execute(['user_id' => $departmentHeadId]);
                    $headRecord = $headQuery->fetch(PDO::FETCH_ASSOC);
                    $headExists = $headRecord &&
                        $headRecord['user_role'] === 'department_head' &&
                        $headRecord['user_status'] === 'active';
                    $unchangedHead = $existingDepartment &&
                        (int) ($existingDepartment['department_head_id'] ?? 0) === $departmentHeadId;
                    if ($headRecord) {
                        $submittedDepartment['department_head_name'] = $headRecord['user_name'];
                    }
                    if (!$headExists && !$unchangedHead) {
                        $departmentErrors[] = 'Select an active user with the Department Head role.';
                    }
                }

                $duplicateNameSql = 'SELECT department_id FROM departments WHERE department_name = :name';
                $duplicateCodeSql = 'SELECT department_id FROM departments WHERE department_code = :code';
                $duplicateParams = ['name' => $departmentName, 'code' => $departmentCode];
                if ($departmentId !== null) {
                    $duplicateNameSql .= ' AND department_id <> :department_id';
                    $duplicateCodeSql .= ' AND department_id <> :department_id';
                    $duplicateParams['department_id'] = $departmentId;
                }
                $duplicateName = $conn->prepare($duplicateNameSql . ' LIMIT 1');
                $duplicateName->execute(array_intersect_key($duplicateParams, ['name' => true, 'department_id' => true]));
                if ($duplicateName->fetchColumn() !== false) {
                    $departmentErrors[] = 'A department with this name already exists.';
                }
                $duplicateCode = $conn->prepare($duplicateCodeSql . ' LIMIT 1');
                $duplicateCode->execute(array_intersect_key($duplicateParams, ['code' => true, 'department_id' => true]));
                if ($duplicateCode->fetchColumn() !== false) {
                    $departmentErrors[] = 'A department with this code already exists.';
                }

                if (!$departmentErrors && $departmentId === null) {
                    $insertDepartment = $conn->prepare(
                        'INSERT INTO departments
                            (department_name, department_code, department_description, department_head_id,
                             department_status, created_at, updated_at)
                         VALUES
                            (:department_name, :department_code, :department_description, :department_head_id,
                             :department_status, NOW(), NOW())'
                    );
                    $insertDepartment->execute([
                        'department_name' => $departmentName,
                        'department_code' => $departmentCode,
                        'department_description' => $departmentDescription !== '' ? $departmentDescription : null,
                        'department_head_id' => $departmentHeadId,
                        'department_status' => $departmentStatus
                    ]);
                    $departmentId = (int) $conn->lastInsertId();
                    userManagementAuditRecord(
                        $conn,
                        $adminId,
                        'departments',
                        $departmentId,
                        'department_created',
                        'Created department #' . $departmentId . '.'
                    );
                    if ($departmentHeadId !== null) {
                        userManagementAuditRecord(
                            $conn,
                            $adminId,
                            'departments',
                            $departmentId,
                            'department_head_assigned',
                            'Assigned user #' . $departmentHeadId . ' as head of department #' . $departmentId . '.'
                        );
                    }
                } elseif (!$departmentErrors && $existingDepartment) {
                    $updateDepartment = $conn->prepare(
                        'UPDATE departments
                         SET department_name = :department_name,
                             department_code = :department_code,
                             department_description = :department_description,
                             department_head_id = :department_head_id,
                             department_status = :department_status,
                             updated_at = NOW()
                         WHERE department_id = :department_id'
                    );
                    $updateDepartment->execute([
                        'department_name' => $departmentName,
                        'department_code' => $departmentCode,
                        'department_description' => $departmentDescription !== '' ? $departmentDescription : null,
                        'department_head_id' => $departmentHeadId,
                        'department_status' => $departmentStatus,
                        'department_id' => $departmentId
                    ]);

                    $departmentDetailsChanged =
                        $existingDepartment['department_name'] !== $departmentName ||
                        $existingDepartment['department_code'] !== $departmentCode ||
                        (string) ($existingDepartment['department_description'] ?? '') !== $departmentDescription ||
                        $existingDepartment['department_status'] !== $departmentStatus;
                    $oldHeadId = $existingDepartment['department_head_id'] === null
                        ? null
                        : (int) $existingDepartment['department_head_id'];
                    if ($departmentDetailsChanged) {
                        userManagementAuditRecord(
                            $conn,
                            $adminId,
                            'departments',
                            $departmentId,
                            'department_updated',
                            'Updated department #' . $departmentId . '.'
                        );
                    }
                    if ($existingDepartment['department_status'] !== $departmentStatus) {
                        userManagementAuditRecord(
                            $conn,
                            $adminId,
                            'departments',
                            $departmentId,
                            $departmentStatus === 'active' ? 'department_activated' : 'department_deactivated',
                            'Changed department #' . $departmentId . ' status to ' .
                                $departmentStatuses[$departmentStatus] . '.'
                        );
                    }
                    if ($oldHeadId !== $departmentHeadId) {
                        $headAction = $oldHeadId === null
                            ? 'department_head_assigned'
                            : ($departmentHeadId === null ? 'department_head_unassigned' : 'department_head_changed');
                        $headDescription = $departmentHeadId === null
                            ? 'Unassigned the department head for department #' . $departmentId . '.'
                            : 'Assigned user #' . $departmentHeadId . ' as head of department #' . $departmentId . '.';
                        userManagementAuditRecord(
                            $conn,
                            $adminId,
                            'departments',
                            $departmentId,
                            $headAction,
                            $headDescription
                        );
                    }
                }

                if ($departmentErrors) {
                    $conn->rollBack();
                } else {
                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => $departmentId !== null && $existingDepartment
                            ? 'Department details saved successfully.'
                            : 'Department created successfully.'
                    ];
                    userManagementRedirect('departments');
                }
            } catch (PDOException $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log($e->getMessage());
                $departmentErrors[] = $e->getCode() === '23000'
                    ? 'A department with this name or code already exists, or the selected head is no longer valid.'
                    : 'Unable to save department details. Please try again.';
            }
        }
    } elseif ($action === 'change_department_status') {
        $activeTab = 'departments';
        $departmentId = userManagementValidatedId($_POST['department_id'] ?? null);
        $newStatus = $_POST['department_status'] ?? null;
        if (
            $departmentId === null ||
            !is_string($newStatus) ||
            !array_key_exists($newStatus, $departmentStatuses)
        ) {
            $pageError = 'The selected department or status is invalid.';
        } else {
            try {
                $conn->beginTransaction();
                $currentQuery = $conn->prepare(
                    'SELECT department_status FROM departments WHERE department_id = :id FOR UPDATE'
                );
                $currentQuery->execute(['id' => $departmentId]);
                $currentStatus = $currentQuery->fetchColumn();
                if ($currentStatus === false) {
                    $pageError = 'The selected department no longer exists.';
                } elseif ($currentStatus !== $newStatus) {
                    $updateStatus = $conn->prepare(
                        'UPDATE departments
                         SET department_status = :status, updated_at = NOW()
                         WHERE department_id = :id'
                    );
                    $updateStatus->execute(['status' => $newStatus, 'id' => $departmentId]);
                    userManagementAuditRecord(
                        $conn,
                        $adminId,
                        'departments',
                        $departmentId,
                        $newStatus === 'active' ? 'department_activated' : 'department_deactivated',
                        'Changed department #' . $departmentId . ' status to ' .
                            $departmentStatuses[$newStatus] . '.'
                    );
                }

                if ($pageError !== '') {
                    $conn->rollBack();
                } else {
                    $conn->commit();
                    $_SESSION['user_management_flash'] = [
                        'type' => 'success',
                        'message' => $currentStatus === $newStatus
                            ? 'The department already has that status.'
                            : 'Department status updated successfully.'
                    ];
                    userManagementRedirect('departments');
                }
            } catch (PDOException $e) {
                if ($conn->inTransaction()) {
                    $conn->rollBack();
                }
                error_log($e->getMessage());
                $pageError = 'Unable to update department status. Please try again.';
            }
        }
    } else {
        http_response_code(400);
        $pageError = 'Invalid user-management action.';
    }
}

$search = '';
if (isset($_GET['search']) && is_string($_GET['search'])) {
    $search = trim($_GET['search']);
    if (strlen($search) > 100) {
        $search = substr($search, 0, 100);
    }
}
$filterRole = isset($_GET['role']) && is_string($_GET['role']) && array_key_exists($_GET['role'], $userRoles)
    ? $_GET['role']
    : '';
$filterStatus = isset($_GET['status']) && is_string($_GET['status']) && array_key_exists($_GET['status'], $userStatuses)
    ? $_GET['status']
    : '';
$filterDepartment = userManagementValidatedId($_GET['department_id'] ?? null);
$filterCategory = userManagementValidatedId($_GET['category_id'] ?? null);
$requestedPage = userManagementValidatedId($_GET['page'] ?? null) ?? 1;
$pageSize = 20;
$departmentSearch = isset($_GET['department_search']) && is_string($_GET['department_search'])
    ? trim(substr($_GET['department_search'], 0, 100))
    : '';
$departmentFilterStatus = isset($_GET['department_status']) &&
    is_string($_GET['department_status']) &&
    array_key_exists($_GET['department_status'], $departmentStatuses)
    ? $_GET['department_status']
    : '';
$requestedDepartmentPage = userManagementValidatedId($_GET['department_page'] ?? null) ?? 1;
$departmentPageSize = 10;

try {
    $departments = $conn->query(
        'SELECT department_id, department_name, department_code, department_status
         FROM departments
         ORDER BY department_name ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $categories = $conn->query(
        'SELECT category_id, category_name, category_status
         FROM categories
         ORDER BY category_name ASC'
    )->fetchAll(PDO::FETCH_ASSOC);
    $departmentHeads = $conn->query(
        "SELECT user_id, user_name
         FROM users
         WHERE user_role = 'department_head'
           AND user_status = 'active'
         ORDER BY user_name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $summary = $conn->query(
        "SELECT COUNT(*) AS total_users,
                COALESCE(SUM(CASE WHEN user_status = 'active' THEN 1 ELSE 0 END), 0) AS active_users,
                COALESCE(SUM(CASE WHEN user_status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive_users,
                COALESCE(SUM(CASE WHEN user_status = 'suspended' THEN 1 ELSE 0 END), 0) AS suspended_users
         FROM users"
    )->fetch(PDO::FETCH_ASSOC);

    $conditions = [];
    $queryParams = [];
    if ($search !== '') {
        $conditions[] = '(u.user_name LIKE :name_search OR u.user_email LIKE :email_search)';
        $queryParams['name_search'] = '%' . $search . '%';
        $queryParams['email_search'] = '%' . $search . '%';
    }
    if ($filterRole !== '') {
        $conditions[] = 'u.user_role = :role';
        $queryParams['role'] = $filterRole;
    }
    if ($filterStatus !== '') {
        $conditions[] = 'u.user_status = :status';
        $queryParams['status'] = $filterStatus;
    }
    if ($filterDepartment !== null) {
        $conditions[] = 'u.department_id = :department_id';
        $queryParams['department_id'] = $filterDepartment;
    }
    if ($filterCategory !== null) {
        $conditions[] = 'u.category_id = :category_id';
        $queryParams['category_id'] = $filterCategory;
    }

    $whereSql = $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '';
    $countQuery = $conn->prepare('SELECT COUNT(*) FROM users AS u' . $whereSql);
    $countQuery->execute($queryParams);
    $filteredUserCount = (int) $countQuery->fetchColumn();
    $pageCount = max(1, (int) ceil($filteredUserCount / $pageSize));
    $currentPage = min($requestedPage, $pageCount);
    $offset = ($currentPage - 1) * $pageSize;

    $usersQuery = $conn->prepare(
        'SELECT u.user_id, u.user_name, u.user_email, u.user_role, u.user_status,
                u.department_id, u.category_id, u.created_at,
                u.last_login_at, d.department_name, d.department_status,
                c.category_name, c.category_status
         FROM users AS u
         LEFT JOIN departments AS d ON d.department_id = u.department_id
         LEFT JOIN categories AS c ON c.category_id = u.category_id' .
            $whereSql .
            ' ORDER BY u.created_at DESC, u.user_id DESC
              LIMIT :page_size OFFSET :page_offset'
    );
    foreach ($queryParams as $parameter => $value) {
        $usersQuery->bindValue(':' . $parameter, $value);
    }
    $usersQuery->bindValue(':page_size', $pageSize, PDO::PARAM_INT);
    $usersQuery->bindValue(':page_offset', $offset, PDO::PARAM_INT);
    $usersQuery->execute();
    $users = $usersQuery->fetchAll(PDO::FETCH_ASSOC);

    $departmentConditions = [];
    $departmentParams = [];
    if ($departmentSearch !== '') {
        $departmentConditions[] = '(d.department_name LIKE :department_name OR d.department_code LIKE :department_code)';
        $departmentParams['department_name'] = '%' . $departmentSearch . '%';
        $departmentParams['department_code'] = '%' . $departmentSearch . '%';
    }
    if ($departmentFilterStatus !== '') {
        $departmentConditions[] = 'd.department_status = :department_status';
        $departmentParams['department_status'] = $departmentFilterStatus;
    }
    $departmentWhereSql = $departmentConditions
        ? ' WHERE ' . implode(' AND ', $departmentConditions)
        : '';
    $departmentCountQuery = $conn->prepare(
        'SELECT COUNT(*) FROM departments AS d' . $departmentWhereSql
    );
    $departmentCountQuery->execute($departmentParams);
    $filteredDepartmentCount = (int) $departmentCountQuery->fetchColumn();
    $departmentPageCount = max(1, (int) ceil($filteredDepartmentCount / $departmentPageSize));
    $departmentCurrentPage = min($requestedDepartmentPage, $departmentPageCount);
    $departmentOffset = ($departmentCurrentPage - 1) * $departmentPageSize;

    $departmentSummary = $conn->query(
        "SELECT COUNT(*) AS total_departments,
                COALESCE(SUM(CASE WHEN department_status = 'active' THEN 1 ELSE 0 END), 0) AS active_departments,
                COALESCE(SUM(CASE WHEN department_status = 'inactive' THEN 1 ELSE 0 END), 0) AS inactive_departments
         FROM departments"
    )->fetch(PDO::FETCH_ASSOC);

    $departmentListQuery = $conn->prepare(
        'SELECT d.department_id, d.department_name, d.department_code, d.department_description,
                d.department_head_id, d.department_status, d.created_at, d.updated_at,
                head.user_name AS department_head_name,
                (SELECT COUNT(*) FROM users AS assigned WHERE assigned.department_id = d.department_id) AS user_count
         FROM departments AS d
         LEFT JOIN users AS head ON head.user_id = d.department_head_id' .
            $departmentWhereSql .
            ' ORDER BY d.department_name ASC, d.department_id ASC
              LIMIT :page_size OFFSET :page_offset'
    );
    foreach ($departmentParams as $parameter => $value) {
        $departmentListQuery->bindValue(':' . $parameter, $value);
    }
    $departmentListQuery->bindValue(':page_size', $departmentPageSize, PDO::PARAM_INT);
    $departmentListQuery->bindValue(':page_offset', $departmentOffset, PDO::PARAM_INT);
    $departmentListQuery->execute();
    $departmentRows = $departmentListQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to load user-management data. Please try again later.');
}

$filterQuery = $_GET;
unset($filterQuery['page']);
$filterQuery['tab'] = 'users';
$pageUrl = static function (int $page) use ($filterQuery): string {
    $query = $filterQuery;
    $query['page'] = $page;
    return 'user-management.php?' . http_build_query($query);
};
$departmentFilterQuery = [
    'tab' => 'departments',
    'department_search' => $departmentSearch,
    'department_status' => $departmentFilterStatus
];
$departmentPageUrl = static function (int $page) use ($departmentFilterQuery): string {
    $query = $departmentFilterQuery;
    $query['department_page'] = $page;
    return 'user-management.php?' . http_build_query($query);
};

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management | UBMS</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #FDF5F7;
            color: #33232A;
            font-family: Roboto, Arial, Helvetica, sans-serif;
        }
        a { color: inherit; text-decoration: none; }
        button, input, select { font: inherit; }
        .dashboard-layout { display: flex; min-height: 100vh; }
        .sidebar {
            width: 250px;
            background: #5A1A32;
            color: #fff;
            display: flex;
            flex-direction: column;
            position: fixed;
            inset: 0 auto 0 0;
            z-index: 20;
        }
        .sidebar-brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 25px 22px;
            border-bottom: 1px solid rgba(255,255,255,.12);
        }
        .sidebar-brand img { width: 43px; height: 43px; object-fit: contain; }
        .brand-name h2 { margin: 0; font-size: 20px; letter-spacing: .5px; }
        .brand-name p { margin: 3px 0 0; color: #E8C9D2; font-size: 10px; }
        .sidebar-section {
            padding: 25px 20px 10px;
            color: #D8B3BF;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 1.2px;
            text-transform: uppercase;
        }
        .sidebar-menu { margin: 0; padding: 0 12px; list-style: none; }
        .sidebar-menu li { margin-bottom: 5px; }
        .sidebar-menu a, .sidebar-bottom button {
            display: flex;
            align-items: center;
            gap: 13px;
            width: 100%;
            padding: 12px 14px;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: #F1DDE3;
            font-size: 13px;
            text-align: left;
            cursor: pointer;
        }
        .sidebar-menu a:hover, .sidebar-bottom button:hover { background: rgba(255,255,255,.10); color: #fff; }
        .sidebar-menu a.active { background: #fff; color: #5A1A32; font-weight: 600; }
        .icon-svg { width: 18px; height: 18px; flex: none; }
        .sidebar-bottom { margin-top: auto; padding: 15px 12px 20px; border-top: 1px solid rgba(255,255,255,.12); }
        .sidebar-bottom form { margin: 0; }
        .main-content { flex: 1; min-width: 0; margin-left: 250px; }
        .topbar-left { display: flex; align-items: center; gap: 12px; }
        .menu-toggle { display: none; border: 0; background: transparent; color: #5A1A32; cursor: pointer; }
        .topbar {
            min-height: 75px;
            padding: 0 30px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #fff;
            box-shadow: 0 2px 12px rgba(63,25,40,.05);
        }
        .page-heading h1 { margin: 0; color: #5A1A32; font-size: 21px; }
        .page-heading p { margin: 5px 0 0; color: #756871; font-size: 12px; }
        .profile { display: flex; align-items: center; gap: 10px; color: #5A1A32; font-size: 13px; font-weight: 700; }
        .profile-avatar {
            width: 36px;
            height: 36px;
            display: grid;
            place-items: center;
            border-radius: 50%;
            background: #F4E5EA;
        }
        .content-wrapper { padding: 30px; }
        .summary-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 15px; margin-bottom: 20px; }
        .summary-card, .panel {
            border: 1px solid #F0DDE4;
            border-radius: 12px;
            background: #fff;
            box-shadow: 0 8px 24px rgba(63,25,40,.06);
        }
        .summary-card { padding: 17px 18px; }
        .summary-card span { display: block; color: #756871; font-size: 12px; }
        .summary-card strong { display: block; margin-top: 8px; color: #5A1A32; font-size: 26px; }
        .panel { margin-bottom: 20px; padding: 20px; }
        .filter-grid { display: grid; grid-template-columns: minmax(190px, 1.5fr) repeat(4, minmax(0, 1fr)); gap: 12px; align-items: end; }
        .filter-actions { display: flex; gap: 8px; grid-column: 1 / -1; }
        .filter-grid > div { min-width: 0; }
        label { display: block; margin-bottom: 6px; color: #4B3440; font-size: 12px; font-weight: 700; }
        input, select {
            width: 100%;
            min-height: 40px;
            padding: 9px 10px;
            border: 1px solid #DCCAD1;
            border-radius: 7px;
            background: #fff;
            color: #33232A;
            font-size: 13px;
        }
        input:focus, select:focus { outline: 2px solid #C9859D; outline-offset: 1px; }
        .button {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 38px;
            padding: 9px 13px;
            border: 0;
            border-radius: 7px;
            background: #742542;
            color: #fff;
            cursor: pointer;
            font-size: 12px;
            font-weight: 700;
        }
        .button:hover { background: #5A1A32; }
        .button-secondary { background: #F4E5EA; color: #5A1A32; }
        .button-secondary:hover { background: #EAD1DA; }
        .notice { margin-bottom: 16px; padding: 12px 14px; border-radius: 8px; font-size: 13px; }
        .notice-success { background: #E7F5EC; color: #245D38; }
        .notice-error { background: #FBEAEC; color: #8C2435; }
        .table-panel { padding: 0; overflow: hidden; }
        .table-heading { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 19px 20px; }
        .table-heading h3 { margin: 0; color: #5A1A32; font-size: 16px; }
        .table-heading p { margin: 5px 0 0; color: #756871; font-size: 12px; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; min-width: 1120px; table-layout: fixed; border-collapse: collapse; }
        th, td { padding: 13px 12px; border-top: 1px solid #F0E5E9; text-align: left; vertical-align: middle; overflow-wrap: anywhere; }
        th:nth-child(1), td:nth-child(1) { width: 7%; }
        th:nth-child(2), td:nth-child(2) { width: 14%; }
        th:nth-child(3), td:nth-child(3) { width: 19%; }
        th:nth-child(4), td:nth-child(4) { width: 13%; }
        th:nth-child(5), td:nth-child(5) { width: 11%; }
        th:nth-child(6), td:nth-child(6) { width: 12%; }
        th:nth-child(7), td:nth-child(7) { width: 9%; }
        th:nth-child(8), td:nth-child(8) { width: 9%; }
        th:nth-child(9), td:nth-child(9) { width: 6%; }
        th { background: #FCF8F9; color: #68525C; font-size: 10px; letter-spacing: .55px; text-transform: uppercase; }
        td { color: #4B3440; font-size: 12px; }
        .user-name { color: #33232A; font-weight: 700; }
        .badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 10px; font-weight: 700; }
        .role-admin, .role-user, .role-department_head, .role-budget_officer, .role-reviewer {
            background: rgba(178,76,99,.12);
            color: #8F3449;
        }
        .status-active { background: #E7F5EC; color: #245D38; }
        .status-inactive { background: #F2E9EC; color: #705B63; }
        .status-suspended { background: #FBEAEC; color: #8C2435; }
        .action-cell { position: relative; text-align: center; }
        .action-menu { position: relative; display: inline-block; }
        .action-menu summary {
            display: grid;
            width: 34px;
            height: 34px;
            place-items: center;
            border: 1px solid #EAD9E0;
            border-radius: 8px;
            color: #5A1A32;
            cursor: pointer;
            font-size: 22px;
            line-height: 1;
            list-style: none;
        }
        .action-menu summary::-webkit-details-marker { display: none; }
        .action-menu summary:hover, .action-menu[open] summary { background: #FDF5F7; }
        .action-menu-items {
            position: absolute;
            top: calc(100% + 6px);
            right: 0;
            z-index: 5;
            display: grid;
            min-width: 155px;
            padding: 5px;
            border: 1px solid #F0DDE4;
            border-radius: 9px;
            background: #fff;
            box-shadow: 0 8px 24px rgba(63,25,40,.14);
        }
        .action-menu-items button {
            padding: 9px 10px;
            border: 0;
            border-radius: 6px;
            background: transparent;
            color: #4B3440;
            cursor: pointer;
            font-size: 12px;
            text-align: left;
        }
        .action-menu-items button:hover { background: #FDF5F7; color: #5A1A32; }
        .empty-state { padding: 36px 15px; color: #756871; text-align: center; white-space: normal; }
        .pagination { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 15px 20px; color: #756871; font-size: 12px; }
        .pagination-links { display: flex; flex-wrap: wrap; gap: 6px; }
        .pagination-links a, .pagination-links span { min-width: 34px; padding: 8px 10px; border: 1px solid #EAD9E0; border-radius: 6px; background: #fff; color: inherit; text-align: center; }
        .pagination-links .current { border-color: #742542; background: #742542; color: #fff; }
        dialog {
            width: min(560px, calc(100% - 28px));
            max-height: 90vh;
            padding: 0;
            border: 1px solid #F0DDE4;
            border-radius: 13px;
            color: #33232A;
            box-shadow: 0 18px 60px rgba(40,15,27,.24);
        }
        dialog::backdrop { background: rgba(37,18,26,.48); }
        .dialog-header, .dialog-body, .dialog-footer { padding: 18px 20px; }
        .dialog-header { display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #F0E5E9; }
        .dialog-header h3 { margin: 0; color: #5A1A32; font-size: 17px; }
        .dialog-body { display: grid; gap: 14px; max-height: 70vh; overflow-y: auto; }
        .detail-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .detail-item { min-width: 0; }
        .detail-item span { display: block; color: #756871; font-size: 11px; }
        .detail-item strong { display: block; margin-top: 5px; overflow-wrap: anywhere; font-size: 13px; }
        .dialog-footer { display: flex; justify-content: flex-end; gap: 8px; border-top: 1px solid #F0E5E9; }
        .form-error { color: #A12B40; font-size: 12px; }
        .management-tabs {
            display: flex;
            gap: 6px;
            margin-bottom: 20px;
            padding: 5px;
            border: 1px solid #F0DDE4;
            border-radius: 10px;
            background: #fff;
            box-shadow: 0 4px 16px rgba(63,25,40,.04);
        }
        .management-tab {
            min-width: 105px;
            padding: 10px 16px;
            border: 0;
            border-radius: 7px;
            background: transparent;
            color: #68525C;
            cursor: pointer;
            font-size: 13px;
            font-weight: 700;
        }
        .management-tab[aria-selected="true"] { background: #742542; color: #fff; }
        .management-tab:focus-visible { outline: 2px solid #C9859D; outline-offset: 2px; }
        [hidden] { display: none !important; }
        .departments-intro {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            margin-bottom: 18px;
        }
        .departments-intro h2 { margin: 0; color: #5A1A32; font-size: 20px; }
        .departments-intro p { margin: 6px 0 0; color: #756871; font-size: 13px; }
        .department-summary-grid { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 15px; margin-bottom: 20px; }
        .department-filters { display: grid; grid-template-columns: minmax(220px, 1fr) minmax(170px, .55fr) auto; gap: 12px; align-items: end; }
        .department-filters .button { white-space: nowrap; }
        .department-filter-actions { display: flex; gap: 8px; }
        .department-table { min-width: 1160px; }
        .department-table th, .department-table td { width: auto; }
        .department-table th:nth-child(1) { width: 7%; }
        .department-table th:nth-child(2) { width: 15%; }
        .department-table th:nth-child(3) { width: 10%; }
        .department-table th:nth-child(4) { width: 14%; }
        .department-table th:nth-child(5) { width: 21%; }
        .department-table th:nth-child(6) { width: 9%; }
        .department-table th:nth-child(7) { width: 12%; }
        .department-table th:nth-child(8) { width: 7%; }
        .department-description { color: #68525C; }
        .department-inactive-row { background: #FCF8F9; }
        .status-inactive-department { background: #F2E9EC; color: #705B63; }
        .department-pagination { border-top: 1px solid #F0E5E9; }
        .dialog-body textarea {
            width: 100%;
            min-height: 100px;
            padding: 10px;
            border: 1px solid #DCCAD1;
            border-radius: 7px;
            color: #33232A;
            font: inherit;
            font-size: 13px;
            resize: vertical;
        }
        .dialog-body textarea:focus { outline: 2px solid #C9859D; outline-offset: 1px; }
        .department-detail-description { grid-column: 1 / -1; }
        @media (max-width: 1100px) {
            .summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .department-table { min-width: 1080px; }
        }
        @media (max-width: 700px) {
            .sidebar { transform: translateX(-100%); }
            .sidebar.open { transform: translateX(0); }
            .main-content { margin-left: 0; }
            .topbar { padding: 0 18px; }
            .menu-toggle { display: grid; place-items: center; padding: 8px; }
            .content-wrapper { padding: 20px 14px; }
            .summary-grid { grid-template-columns: repeat(2, 1fr); gap: 10px; }
            .summary-card { padding: 14px; }
            .summary-card strong { font-size: 22px; }
            .filter-grid { grid-template-columns: 1fr 1fr; }
            .department-summary-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
            .departments-intro { align-items: stretch; flex-direction: column; }
            .departments-intro .button { align-self: flex-start; }
            .department-filters { grid-template-columns: 1fr 1fr; }
            .department-filters > div:first-of-type { grid-column: 1 / -1; }
        }
        @media (max-width: 430px) {
            .summary-grid, .department-summary-grid, .filter-grid, .detail-grid { grid-template-columns: minmax(0, 1fr); }
            .filter-actions, .pagination { align-items: stretch; flex-direction: column; }
            .department-filters { grid-template-columns: minmax(0, 1fr); }
            .department-filters > div:first-of-type { grid-column: auto; }
            .management-tab { flex: 1; }
        }
    </style>
</head>
<body>
<svg aria-hidden="true" focusable="false" style="position:absolute;width:0;height:0;overflow:hidden">
    <symbol id="icon-home" viewBox="0 0 24 24"><path d="m3 10 9-7 9 7v10a1 1 0 0 1-1 1h-6v-7h-4v7H4a1 1 0 0 1-1-1z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></symbol>
    <symbol id="icon-file" viewBox="0 0 24 24"><path d="M5 3h10l4 4v14H5zM15 3v5h4M8 12h8M8 16h8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></symbol>
    <symbol id="icon-pie" viewBox="0 0 24 24"><path d="M11 3a9 9 0 1 0 10 10h-9zM14 3v7h7a9 9 0 0 0-7-7z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></symbol>
    <symbol id="icon-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 5.2a3.4 3.4 0 0 1 0 6.6M18 14a5.5 5.5 0 0 1 3.5 5.2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></symbol>
    <symbol id="icon-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></symbol>
    <symbol id="icon-user" viewBox="0 0 24 24"><circle cx="12" cy="8" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M4 21a8 8 0 0 1 16 0" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></symbol>
    <symbol id="icon-gear" viewBox="0 0 24 24"><path d="M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1-1.8 3.1-.2-.1a1.7 1.7 0 0 0-1.9.3l-.2.2h-3.6l-.1-.2a1.7 1.7 0 0 0-1.6-1.1h-.3l-3.1-1.8.1-.2a1.7 1.7 0 0 0-.3-1.9l-.2-.2v-3.6l.2-.1a1.7 1.7 0 0 0 1.1-1.6v-.3l1.8-3.1.2.1a1.7 1.7 0 0 0 1.9-.3l.2-.2h3.6l.1.2a1.7 1.7 0 0 0 1.6 1.1h.3l3.1 1.8-.1.2a1.7 1.7 0 0 0 .3 1.9l.2.2v3.6z" fill="none" stroke="currentColor" stroke-width="1.5"/></symbol>
    <symbol id="icon-logout" viewBox="0 0 24 24"><path d="M10 17l5-5-5-5M15 12H3M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></symbol>
</svg>
<div class="dashboard-layout">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-brand">
            <img src="../assets/images/ku-logo.png" alt="Kathmandu University Logo">
            <div class="brand-name"><h2>UBMS</h2><p>KU Budget Management</p></div>
        </div>
        <p class="sidebar-section">Main Menu</p>
        <ul class="sidebar-menu">
            <li><a href="admin-dash.php"><svg class="icon-svg" aria-hidden="true"><use href="#icon-home"></use></svg>Dashboard</a></li>
            <li><a href="requests.php"><svg class="icon-svg" aria-hidden="true"><use href="#icon-file"></use></svg>Budget Requests</a></li>
            <li><a href="allocations.php"><svg class="icon-svg" aria-hidden="true"><use href="#icon-pie"></use></svg>Budget Allocations</a></li>
            <li><a href="user-management.php" class="active" aria-current="page"><svg class="icon-svg" aria-hidden="true"><use href="#icon-users"></use></svg>User Management</a></li>
        </ul>
        <p class="sidebar-section">Account</p>
        <ul class="sidebar-menu">
            <li><a href="profile.php"><svg class="icon-svg" aria-hidden="true"><use href="#icon-user"></use></svg>My Profile</a></li>
            <li><a href="settings.php"><svg class="icon-svg" aria-hidden="true"><use href="#icon-gear"></use></svg>Settings</a></li>
        </ul>
        <div class="sidebar-bottom">
            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
                <button type="submit"><svg class="icon-svg" aria-hidden="true"><use href="#icon-logout"></use></svg>Sign Out</button>
            </form>
        </div>
    </aside>
    <main class="main-content">
        <header class="topbar">
            <div class="topbar-left">
                <button class="menu-toggle" id="menuToggle" type="button" aria-label="Toggle navigation">
                    <svg class="icon-svg" aria-hidden="true"><use href="#icon-menu"></use></svg>
                </button>
                <div class="page-heading">
                    <h1>User Management</h1>
                    <p>University Budget Management System</p>
                </div>
            </div>
            <div class="profile">
                <span class="profile-avatar"><?php echo userManagementEscape(strtoupper(substr((string) $adminName, 0, 1))); ?></span>
                <span><?php echo userManagementEscape($adminName); ?></span>
            </div>
        </header>
        <div class="content-wrapper">
            <?php if (is_array($flashMessage) && isset($flashMessage['message'])): ?>
                <div class="notice notice-success" role="status"><?php echo userManagementEscape($flashMessage['message']); ?></div>
            <?php endif; ?>
            <?php if ($pageError !== ''): ?>
                <div class="notice notice-error" role="alert"><?php echo userManagementEscape($pageError); ?></div>
            <?php endif; ?>
            <?php foreach ($formErrors as $formError): ?>
                <div class="notice notice-error" role="alert"><?php echo userManagementEscape($formError); ?></div>
            <?php endforeach; ?>

            <nav class="management-tabs" role="tablist" aria-label="User management sections">
                <button class="management-tab" id="usersTab" type="button" role="tab"
                    aria-controls="usersPanel" aria-selected="<?php echo $activeTab === 'users' ? 'true' : 'false'; ?>"
                    tabindex="<?php echo $activeTab === 'users' ? '0' : '-1'; ?>">Users</button>
                <button class="management-tab" id="departmentsTab" type="button" role="tab"
                    aria-controls="departmentsPanel" aria-selected="<?php echo $activeTab === 'departments' ? 'true' : 'false'; ?>"
                    tabindex="<?php echo $activeTab === 'departments' ? '0' : '-1'; ?>">Departments</button>
            </nav>

            <div id="usersPanel" role="tabpanel" aria-labelledby="usersTab" <?php echo $activeTab === 'users' ? '' : 'hidden'; ?>>
            <section class="summary-grid" aria-label="User account statistics">
                <article class="summary-card"><span>Total Users</span><strong data-summary="total"><?php echo (int) $summary['total_users']; ?></strong></article>
                <article class="summary-card"><span>Active Users</span><strong data-summary="active"><?php echo (int) $summary['active_users']; ?></strong></article>
                <article class="summary-card"><span>Inactive Users</span><strong data-summary="inactive"><?php echo (int) $summary['inactive_users']; ?></strong></article>
                <article class="summary-card"><span>Suspended Users</span><strong data-summary="suspended"><?php echo (int) $summary['suspended_users']; ?></strong></article>
            </section>

            <section class="panel" aria-label="Search and filter users">
                <form method="get" action="user-management.php" class="filter-grid">
                    <input type="hidden" name="tab" value="users">
                    <div>
                        <label for="userSearch">Search name or email</label>
                        <input id="userSearch" type="search" name="search" maxlength="100" value="<?php echo userManagementEscape($search); ?>" placeholder="Search users">
                    </div>
                    <div>
                        <label for="roleFilter">User Role</label>
                        <select id="roleFilter" name="role">
                            <option value="">All roles</option>
                            <?php foreach ($userRoles as $roleValue => $roleLabel): ?>
                                <option value="<?php echo userManagementEscape($roleValue); ?>" <?php echo $filterRole === $roleValue ? 'selected' : ''; ?>><?php echo userManagementEscape($roleLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="departmentFilter">Department</label>
                        <select id="departmentFilter" name="department_id">
                            <option value="">All departments</option>
                            <?php foreach ($departments as $department): ?>
                                <option value="<?php echo (int) $department['department_id']; ?>" <?php echo $filterDepartment === (int) $department['department_id'] ? 'selected' : ''; ?>><?php echo userManagementEscape($department['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="categoryFilter">Category</label>
                        <select id="categoryFilter" name="category_id">
                            <option value="">All categories</option>
                            <?php foreach ($categories as $category): ?>
                                <option value="<?php echo (int) $category['category_id']; ?>" <?php echo $filterCategory === (int) $category['category_id'] ? 'selected' : ''; ?>><?php echo userManagementEscape($category['category_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label for="statusFilter">Account Status</label>
                        <select id="statusFilter" name="status">
                            <option value="">All statuses</option>
                            <?php foreach ($userStatuses as $statusValue => $statusLabel): ?>
                                <option value="<?php echo userManagementEscape($statusValue); ?>" <?php echo $filterStatus === $statusValue ? 'selected' : ''; ?>><?php echo userManagementEscape($statusLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <button class="button" type="submit">Apply Filters</button>
                        <a class="button button-secondary" href="user-management.php?tab=users">Clear Filters</a>
                    </div>
                </form>
            </section>

            <section class="panel table-panel" aria-label="User accounts">
                <div class="table-heading">
                    <div>
                        <h3>Registered Users</h3>
                        <p><?php echo $filteredUserCount; ?> matching account<?php echo $filteredUserCount === 1 ? '' : 's'; ?></p>
                    </div>
                    <button class="button" id="addUserButton" type="button">Add User</button>
                </div>
                <div class="table-wrap">
                    <table>
                        <thead>
                        <tr>
                            <th>User ID</th><th>Name</th><th>Email</th><th>Department</th><th>Category</th>
                            <th>Role</th><th>Status</th><th>Registered Date</th><th>Actions</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php if (!$users): ?>
                            <tr><td class="empty-state" colspan="9">No users match the selected search and filters.</td></tr>
                        <?php else: ?>
                            <?php foreach ($users as $user): ?>
                                <?php
                                $roleValue = (string) $user['user_role'];
                                $statusValue = (string) ($user['user_status'] ?? '');
                                $displayRole = $userRoles[$roleValue] ?? $roleValue;
                                $displayStatus = $userStatuses[$statusValue] ?? 'Unknown';
                                $registeredDate = $user['created_at']
                                    ? date('Y-m-d', strtotime((string) $user['created_at']))
                                    : '—';
                                ?>
                                <tr data-user-id="<?php echo (int) $user['user_id']; ?>">
                                    <td>#<?php echo (int) $user['user_id']; ?></td>
                                    <td class="user-name"><?php echo userManagementEscape($user['user_name']); ?></td>
                                    <td><?php echo userManagementEscape($user['user_email']); ?></td>
                                    <td><?php echo userManagementEscape($user['department_name'] ?? 'Not assigned'); ?></td>
                                    <td><?php echo userManagementEscape($user['category_name'] ?? 'Not assigned'); ?></td>
                                    <td><span class="badge role-<?php echo userManagementEscape($roleValue); ?>"><?php echo userManagementEscape($displayRole); ?></span></td>
                                    <td><span class="badge status-<?php echo userManagementEscape($statusValue); ?>"><?php echo userManagementEscape($displayStatus); ?></span></td>
                                    <td><?php echo userManagementEscape($registeredDate); ?></td>
                                    <td class="action-cell">
                                        <details class="action-menu">
                                            <summary aria-label="Actions for <?php echo userManagementEscape($user['user_name']); ?>">⋮</summary>
                                            <div class="action-menu-items">
                                                <button class="view-user" type="button"
                                                    data-name="<?php echo userManagementEscape($user['user_name']); ?>"
                                                    data-email="<?php echo userManagementEscape($user['user_email']); ?>"
                                                    data-role="<?php echo userManagementEscape($displayRole); ?>"
                                                    data-department="<?php echo userManagementEscape($user['department_name'] ?? 'Not assigned'); ?>"
                                                    data-category="<?php echo userManagementEscape($user['category_name'] ?? 'Not assigned'); ?>"
                                                    data-status="<?php echo userManagementEscape($displayStatus); ?>"
                                                    data-registered="<?php echo userManagementEscape($user['created_at'] ?? '—'); ?>"
                                                    data-last-login="<?php echo userManagementEscape($user['last_login_at'] ?? '—'); ?>">View Details</button>
                                                <button class="edit-user" type="button"
                                                    data-id="<?php echo (int) $user['user_id']; ?>"
                                                    data-name="<?php echo userManagementEscape($user['user_name']); ?>"
                                                    data-email="<?php echo userManagementEscape($user['user_email']); ?>"
                                                    data-role="<?php echo userManagementEscape($roleValue); ?>"
                                                    data-department-id="<?php echo userManagementEscape($user['department_id'] ?? ''); ?>"
                                                    data-department-status="<?php echo userManagementEscape($user['department_status'] ?? ''); ?>"
                                                    data-category-id="<?php echo userManagementEscape($user['category_id'] ?? ''); ?>"
                                                    data-category-status="<?php echo userManagementEscape($user['category_status'] ?? ''); ?>">Edit User</button>
                                                <button class="change-status" type="button"
                                                    data-id="<?php echo (int) $user['user_id']; ?>"
                                                    data-name="<?php echo userManagementEscape($user['user_name']); ?>"
                                                    data-status="<?php echo userManagementEscape($statusValue); ?>">Change Status</button>
                                            </div>
                                        </details>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="pagination">
                    <span>Page <?php echo $currentPage; ?> of <?php echo $pageCount; ?></span>
                    <nav class="pagination-links" aria-label="User table pages">
                        <?php if ($currentPage > 1): ?>
                            <a href="<?php echo userManagementEscape($pageUrl($currentPage - 1)); ?>" aria-label="Previous page">‹</a>
                        <?php endif; ?>
                        <?php
                        $firstPage = max(1, $currentPage - 2);
                        $lastPage = min($pageCount, $currentPage + 2);
                        for ($pageNumber = $firstPage; $pageNumber <= $lastPage; $pageNumber++):
                        ?>
                            <?php if ($pageNumber === $currentPage): ?>
                                <span class="current" aria-current="page"><?php echo $pageNumber; ?></span>
                            <?php else: ?>
                                <a href="<?php echo userManagementEscape($pageUrl($pageNumber)); ?>"><?php echo $pageNumber; ?></a>
                            <?php endif; ?>
                        <?php endfor; ?>
                        <?php if ($currentPage < $pageCount): ?>
                            <a href="<?php echo userManagementEscape($pageUrl($currentPage + 1)); ?>" aria-label="Next page">›</a>
                        <?php endif; ?>
                    </nav>
                </div>
            </section>
            </div>

<?php include __DIR__ . '/department-management.php'; ?>
        </div>
    </main>
</div>

<dialog id="addUserDialog" aria-labelledby="addUserDialogTitle">
    <form method="post" action="user-management.php?tab=users" id="addUserForm">
        <div class="dialog-header">
            <h3 id="addUserDialogTitle">Add User</h3>
            <button class="button button-secondary dialog-close" type="button">Close</button>
        </div>
        <div class="dialog-body">
            <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="add_user">
            <?php if ($submittedUser !== null && $formErrors): ?>
                <p class="form-error" role="alert"><?php echo userManagementEscape(implode(' ', $formErrors)); ?></p>
            <?php endif; ?>
            <div><label for="addUserName">Full Name</label><input id="addUserName" name="user_name" maxlength="150" required value="<?php echo userManagementEscape($submittedUser['user_name'] ?? ''); ?>"></div>
            <div><label for="addUserEmail">Institutional Email</label><input id="addUserEmail" name="user_email" type="email" maxlength="190" required value="<?php echo userManagementEscape($submittedUser['user_email'] ?? ''); ?>"></div>
            <div>
                <label for="addUserDepartment">Department</label>
                <select id="addUserDepartment" name="department_id">
                    <option value="">Not assigned</option>
                    <?php foreach ($departments as $department): ?>
                        <?php if ($department['department_status'] === 'active'): ?>
                            <option value="<?php echo (int) $department['department_id']; ?>" <?php echo ($submittedUser['department_id'] ?? '') === (string) $department['department_id'] ? 'selected' : ''; ?>><?php echo userManagementEscape($department['department_name']); ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="addUserCategory">Category</label>
                <select id="addUserCategory" name="category_id">
                    <option value="">Not assigned</option>
                    <?php foreach ($categories as $category): ?>
                        <?php if ($category['category_status'] === 'active'): ?>
                            <option value="<?php echo (int) $category['category_id']; ?>" <?php echo ($submittedUser['category_id'] ?? '') === (string) $category['category_id'] ? 'selected' : ''; ?>><?php echo userManagementEscape($category['category_name']); ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="addUserRole">Role</label>
                <select id="addUserRole" name="user_role" required>
                    <?php foreach ($userRoles as $roleValue => $roleLabel): ?>
                        <option value="<?php echo userManagementEscape($roleValue); ?>" <?php echo ($submittedUser['user_role'] ?? 'user') === $roleValue ? 'selected' : ''; ?>><?php echo userManagementEscape($roleLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label for="addUserPassword">Temporary Password</label><input id="addUserPassword" name="temporary_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
            <div><label for="addUserConfirmPassword">Confirm Password</label><input id="addUserConfirmPassword" name="confirm_password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required></div>
        </div>
        <div class="dialog-footer">
            <button class="button button-secondary dialog-close" type="button">Cancel</button>
            <button class="button" type="submit">Create User</button>
        </div>
    </form>
</dialog>

<dialog id="viewDialog" aria-labelledby="viewDialogTitle">
    <div class="dialog-header">
        <h3 id="viewDialogTitle">User Details</h3>
        <button class="button button-secondary dialog-close" type="button">Close</button>
    </div>
    <div class="dialog-body detail-grid">
        <div class="detail-item"><span>Name</span><strong data-detail="name"></strong></div>
        <div class="detail-item"><span>Email</span><strong data-detail="email"></strong></div>
        <div class="detail-item"><span>Role</span><strong data-detail="role"></strong></div>
        <div class="detail-item"><span>Department</span><strong data-detail="department"></strong></div>
        <div class="detail-item"><span>Category</span><strong data-detail="category"></strong></div>
        <div class="detail-item"><span>Account Status</span><strong data-detail="status"></strong></div>
        <div class="detail-item"><span>Registration Date</span><strong data-detail="registered"></strong></div>
        <div class="detail-item"><span>Last Login</span><strong data-detail="last-login"></strong></div>
    </div>
    <div class="dialog-footer"><button class="button dialog-close" type="button">Done</button></div>
</dialog>

<dialog id="editDialog" aria-labelledby="editDialogTitle">
    <form method="post" action="user-management.php?tab=users" id="editUserForm">
        <div class="dialog-header">
            <h3 id="editDialogTitle">Edit User</h3>
            <button class="button button-secondary dialog-close" type="button">Close</button>
        </div>
        <div class="dialog-body">
            <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="save_user">
            <input type="hidden" id="editUserId" name="user_id">
            <input type="hidden" id="editDepartmentStatus" name="current_department_status">
            <input type="hidden" id="editCategoryStatus" name="current_category_status">
            <?php if ($submittedEdit !== null && $formErrors): ?>
                <p class="form-error" id="editUserError" role="alert"><?php echo userManagementEscape(implode(' ', $formErrors)); ?></p>
            <?php else: ?>
                <p class="form-error" id="editUserError" role="alert" hidden></p>
            <?php endif; ?>
            <div><label for="editUserName">Name</label><input id="editUserName" name="user_name" minlength="2" maxlength="150" required></div>
            <div><label for="editUserEmail">Email</label><input id="editUserEmail" name="user_email" type="email" maxlength="190" required></div>
            <div><label for="editUserRole">Role</label>
                <select id="editUserRole" name="user_role" required>
                    <?php foreach ($userRoles as $roleValue => $roleLabel): ?>
                        <option value="<?php echo userManagementEscape($roleValue); ?>"><?php echo userManagementEscape($roleLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label for="editDepartment">Department</label>
                <select id="editDepartment" name="department_id">
                    <option value="">No department</option>
                    <?php foreach ($departments as $department): ?>
                        <option value="<?php echo (int) $department['department_id']; ?>" data-inactive="<?php echo $department['department_status'] === 'inactive' ? '1' : '0'; ?>" <?php echo $department['department_status'] === 'inactive' ? 'disabled' : ''; ?>><?php echo userManagementEscape($department['department_name'] . ($department['department_status'] === 'inactive' ? ' (Inactive)' : '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div><label for="editCategory">Category</label>
                <select id="editCategory" name="category_id">
                    <option value="">No category</option>
                    <?php foreach ($categories as $category): ?>
                        <option value="<?php echo (int) $category['category_id']; ?>" data-inactive="<?php echo $category['category_status'] === 'inactive' ? '1' : '0'; ?>" <?php echo $category['category_status'] === 'inactive' ? 'disabled' : ''; ?>><?php echo userManagementEscape($category['category_name'] . ($category['category_status'] === 'inactive' ? ' (Inactive)' : '')); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="dialog-footer">
            <button class="button button-secondary dialog-close" type="button">Cancel</button>
            <button class="button" type="submit">Save Changes</button>
        </div>
    </form>
</dialog>

<dialog id="statusDialog" aria-labelledby="statusDialogTitle">
    <form method="post" action="user-management.php?tab=users" id="statusChangeForm">
        <div class="dialog-header">
            <h3 id="statusDialogTitle">Change Account Status</h3>
            <button class="button button-secondary dialog-close" type="button">Close</button>
        </div>
        <div class="dialog-body">
            <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="change_status">
            <input type="hidden" name="user_id" id="statusUserId">
            <p>Choose a new status for <strong id="statusUserName"></strong>.</p>
            <div>
                <label for="statusSelect">Account Status</label>
                <select id="statusSelect" name="user_status" required>
                    <?php foreach ($userStatuses as $statusValue => $statusLabel): ?>
                        <option value="<?php echo userManagementEscape($statusValue); ?>"><?php echo userManagementEscape($statusLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="dialog-footer">
            <button class="button button-secondary dialog-close" type="button">Cancel</button>
            <button class="button" type="submit">Confirm Status Change</button>
        </div>
    </form>
</dialog>

<script>
    const sidebar = document.getElementById('sidebar');
    const menuToggle = document.getElementById('menuToggle');
    const usersTab = document.getElementById('usersTab');
    const departmentsTab = document.getElementById('departmentsTab');
    const usersPanel = document.getElementById('usersPanel');
    const departmentsPanel = document.getElementById('departmentsPanel');
    const addUserDialog = document.getElementById('addUserDialog');
    const viewDialog = document.getElementById('viewDialog');
    const editDialog = document.getElementById('editDialog');
    const statusDialog = document.getElementById('statusDialog');
    const departmentFormDialog = document.getElementById('departmentFormDialog');
    const departmentDetailsDialog = document.getElementById('departmentDetailsDialog');
    const departmentStatusDialog = document.getElementById('departmentStatusDialog');

    function setManagementTab(activeTab) {
        const showDepartments = activeTab === departmentsTab;
        usersPanel.hidden = showDepartments;
        departmentsPanel.hidden = !showDepartments;
        usersTab.setAttribute('aria-selected', String(!showDepartments));
        departmentsTab.setAttribute('aria-selected', String(showDepartments));
        usersTab.tabIndex = showDepartments ? -1 : 0;
        departmentsTab.tabIndex = showDepartments ? 0 : -1;
    }

    [usersTab, departmentsTab].forEach((tab, index, tabs) => {
        tab.addEventListener('click', () => setManagementTab(tab));
        tab.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                event.preventDefault();
                const nextTab = tabs[(index + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length];
                nextTab.focus();
                setManagementTab(nextTab);
            }
        });
    });

    menuToggle.addEventListener('click', () => sidebar.classList.toggle('open'));
    document.addEventListener('click', (event) => {
        if (
            window.innerWidth <= 700 &&
            sidebar.classList.contains('open') &&
            !sidebar.contains(event.target) &&
            !menuToggle.contains(event.target)
        ) {
            sidebar.classList.remove('open');
        }
    });

    document.getElementById('addUserButton').addEventListener('click', () => {
        document.getElementById('addUserForm').reset();
        addUserDialog.showModal();
    });
    document.getElementById('addDepartmentButton').addEventListener('click', () => {
        const form = document.getElementById('departmentForm');
        const headSelect = document.getElementById('departmentHeadInput');
        headSelect.querySelectorAll('[data-current-head]').forEach((option) => option.remove());
        form.reset();
        document.getElementById('departmentFormTitle').textContent = 'Add Department';
        document.getElementById('departmentFormId').value = '';
        document.getElementById('departmentFormError').hidden = true;
        departmentFormDialog.showModal();
    });
    function setExistingOption(select, value, status) {
        Array.from(select.options).forEach((option) => {
            option.disabled = option.dataset.inactive === '1';
        });
        const selected = Array.from(select.options).find((option) => option.value === value);
        if (selected && status === 'inactive') selected.disabled = false;
        select.value = value;
    }

    editDialog.addEventListener('close', () => {
        ['editDepartment', 'editCategory'].forEach((id) => {
            const select = document.getElementById(id);
            Array.from(select.options).forEach((option) => {
                option.disabled = option.dataset.inactive === '1';
            });
        });
    });

    document.querySelectorAll('.view-user').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            ['name', 'email', 'role', 'department', 'category', 'status', 'registered', 'last-login']
                .forEach((key) => {
                    viewDialog.querySelector('[data-detail="' + key + '"]').textContent =
                        button.getAttribute('data-' + key) || 'Not assigned';
                });
            viewDialog.showModal();
        });
    });

    document.querySelectorAll('.edit-user').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            document.getElementById('editUserId').value = button.dataset.id || '';
            document.getElementById('editUserName').value = button.dataset.name || '';
            document.getElementById('editUserEmail').value = button.dataset.email || '';
            document.getElementById('editUserRole').value = button.dataset.role || 'user';
            document.getElementById('editDepartmentStatus').value = button.dataset.departmentStatus || '';
            document.getElementById('editCategoryStatus').value = button.dataset.categoryStatus || '';
            setExistingOption(
                document.getElementById('editDepartment'),
                button.dataset.departmentId || '',
                button.dataset.departmentStatus || ''
            );
            setExistingOption(
                document.getElementById('editCategory'),
                button.dataset.categoryId || '',
                button.dataset.categoryStatus || ''
            );
            editDialog.showModal();
        });
    });

    document.querySelectorAll('.change-status').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            document.getElementById('statusUserId').value = button.dataset.id || '';
            document.getElementById('statusUserName').textContent = button.dataset.name || '';
            document.getElementById('statusSelect').value = button.dataset.status || 'active';
            statusDialog.showModal();
        });
    });

    function setDepartmentDetails(button) {
        const values = {
            id: '#' + (button.dataset.id || ''),
            name: button.dataset.name,
            code: button.dataset.code,
            head: button.dataset.head || 'Not assigned',
            status: button.dataset.status === 'active' ? 'Active' : 'Inactive',
            'user-count': button.dataset.userCount || '0',
            created: button.dataset.created || '—',
            updated: button.dataset.updated || '—',
            description: button.dataset.description || 'Not provided'
        };
        Object.keys(values).forEach((key) => {
            departmentDetailsDialog.querySelector('[data-department-detail="' + key + '"]').textContent =
                values[key];
        });
    }

    function setDepartmentForm(button) {
        const headSelect = document.getElementById('departmentHeadInput');
        headSelect.querySelectorAll('[data-current-head]').forEach((option) => option.remove());
        const headId = button.dataset.headId || '';
        const headIsActive = button.dataset.headActive === '1';
        if (headId && !Array.from(headSelect.options).some((option) => option.value === headId)) {
            const currentHead = document.createElement('option');
            currentHead.value = headId;
            currentHead.textContent = (button.dataset.head || 'Previously assigned user') + ' (current assignment)';
            currentHead.disabled = true;
            currentHead.dataset.currentHead = 'true';
            headSelect.appendChild(currentHead);
        }
        const selectedHead = Array.from(headSelect.options).find((option) => option.value === headId);
        if (selectedHead && !headIsActive) selectedHead.disabled = false;

        document.getElementById('departmentFormTitle').textContent = 'Edit Department';
        document.getElementById('departmentFormId').value = button.dataset.id || '';
        document.getElementById('departmentNameInput').value = button.dataset.name || '';
        document.getElementById('departmentCodeInput').value = button.dataset.code || '';
        document.getElementById('departmentDescriptionInput').value = button.dataset.description || '';
        headSelect.value = headId;
        document.getElementById('departmentFormStatus').value = button.dataset.status || 'active';
        departmentFormDialog.showModal();
    }

    document.querySelectorAll('.view-department').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            setDepartmentDetails(button);
            departmentDetailsDialog.showModal();
        });
    });

    document.querySelectorAll('.edit-department').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            setDepartmentForm(button);
        });
    });

    document.querySelectorAll('.change-department-status').forEach((button) => {
        button.addEventListener('click', () => {
            button.closest('.action-menu').open = false;
            const nextStatus = button.dataset.status === 'active' ? 'inactive' : 'active';
            document.getElementById('departmentStatusId').value = button.dataset.id || '';
            document.getElementById('departmentStatusValue').value = nextStatus;
            document.getElementById('departmentStatusConfirmation').textContent = nextStatus === 'inactive'
                ? 'Deactivate ' + button.dataset.name + '? Existing users and budget requests will remain associated.'
                : 'Activate ' + button.dataset.name + '?';
            departmentStatusDialog.showModal();
        });
    });

    document.querySelectorAll('.dialog-close').forEach((button) => {
        button.addEventListener('click', () => button.closest('dialog').close());
    });

    <?php if ($submittedUser !== null && $formErrors): ?>
        addUserDialog.showModal();
    <?php elseif ($submittedEdit !== null && $formErrors): ?>
        document.getElementById('editUserId').value =
            <?php echo json_encode($submittedEdit['user_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        document.getElementById('editUserName').value =
            <?php echo json_encode($submittedEdit['user_name'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        document.getElementById('editUserEmail').value =
            <?php echo json_encode($submittedEdit['user_email'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        document.getElementById('editUserRole').value =
            <?php echo json_encode($submittedEdit['user_role'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        document.getElementById('editDepartmentStatus').value =
            <?php echo json_encode($submittedEdit['department_status'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        document.getElementById('editCategoryStatus').value =
            <?php echo json_encode($submittedEdit['category_status'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        setExistingOption(
            document.getElementById('editDepartment'),
            <?php echo json_encode($submittedEdit['department_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            <?php echo json_encode($submittedEdit['department_status'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        );
        setExistingOption(
            document.getElementById('editCategory'),
            <?php echo json_encode($submittedEdit['category_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
            <?php echo json_encode($submittedEdit['category_status'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
        );
        editDialog.showModal();
    <?php endif; ?>
    <?php if ($submittedDepartment !== null && $departmentErrors): ?>
        document.getElementById('departmentFormTitle').textContent =
            <?php echo json_encode($submittedDepartment['department_id'] !== '' ? 'Edit Department' : 'Add Department'); ?>;
        const submittedHeadId =
            <?php echo json_encode($submittedDepartment['department_head_id'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const departmentHeadSelect = document.getElementById('departmentHeadInput');
        if (
            submittedHeadId &&
            !Array.from(departmentHeadSelect.options).some((option) => option.value === submittedHeadId)
        ) {
            const currentHead = document.createElement('option');
            currentHead.value = submittedHeadId;
            currentHead.textContent =
                <?php echo json_encode($submittedDepartment['department_head_name'] ?? 'Previously assigned user', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?> +
                ' (current assignment)';
            currentHead.dataset.currentHead = 'true';
            departmentHeadSelect.appendChild(currentHead);
        }
        departmentHeadSelect.value = submittedHeadId || '';
        departmentFormDialog.showModal();
    <?php endif; ?>
</script>
</body>
</html>
