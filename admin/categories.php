<?php

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/auth.php';

ubms_require_authenticated('../index.php');

require_once __DIR__ . '/../database/db-config.php';

try {
    ubms_require_role($conn, 'admin', '../index.php');
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to verify category-management access. Please try again later.');
}

if (!isset($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function categoryPageEscape($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (!in_array($_SERVER['REQUEST_METHOD'], ['GET', 'POST'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit('Method not allowed.');
}

$categoryForm = [
    'category_name' => '',
    'description' => ''
];
$editingCategoryId = null;
$formErrors = [];
$pageError = '';
$flashMessage = $_SESSION['category_flash'] ?? null;
unset($_SESSION['category_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? null;

    if (
        !is_string($submittedToken) ||
        !hash_equals($csrfToken, $submittedToken)
    ) {
        http_response_code(403);
        exit('Invalid request. Please try again.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $rawCategoryId = $_POST['category_id'] ?? '';
        $rawCategoryName = $_POST['category_name'] ?? '';
        $rawDescription = $_POST['description'] ?? '';

        if (is_string($rawCategoryName)) {
            $normalizedName = preg_replace('/\s+/u', ' ', trim($rawCategoryName));
            $categoryForm['category_name'] = $normalizedName === null
                ? trim($rawCategoryName)
                : $normalizedName;
        }

        if (is_string($rawDescription)) {
            $categoryForm['description'] = trim($rawDescription);
        }

        if (!is_string($rawCategoryName)) {
            $formErrors['category_name'] = 'Please enter a valid category name.';
        } elseif ($categoryForm['category_name'] === '') {
            $formErrors['category_name'] = 'Please enter a category name.';
        } else {
            $nameLength = preg_match_all('/./us', $categoryForm['category_name']);

            if ($nameLength === false) {
                $formErrors['category_name'] = 'Please enter a valid category name.';
            } elseif ($nameLength > 150) {
                $formErrors['category_name'] = 'Category names must not exceed 150 characters.';
            }
        }

        if (!is_string($rawDescription)) {
            $formErrors['description'] = 'Please enter a valid description.';
        } elseif (
            preg_match('//u', $categoryForm['description']) !== 1 ||
            strlen($categoryForm['description']) > 65535
        ) {
            $formErrors['description'] = 'The description is invalid or too long.';
        }

        if ($rawCategoryId !== '') {
            if (!is_string($rawCategoryId) && !is_int($rawCategoryId)) {
                $formErrors['form'] = 'The selected category is invalid.';
            } else {
                $validatedCategoryId = filter_var(
                    (string) $rawCategoryId,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if ($validatedCategoryId === false) {
                    $formErrors['form'] = 'The selected category is invalid.';
                } else {
                    $editingCategoryId = (int) $validatedCategoryId;
                }
            }
        }

        try {
            if ($editingCategoryId !== null) {
                $existingCategory = $conn->prepare(
                    'SELECT id FROM categories WHERE id = :id LIMIT 1'
                );
                $existingCategory->execute(['id' => $editingCategoryId]);

                if ($existingCategory->fetchColumn() === false) {
                    $formErrors['form'] = 'The category you are editing no longer exists.';
                }
            }

            if (!$formErrors) {
                if ($editingCategoryId === null) {
                    $duplicateCategory = $conn->prepare(
                        'SELECT id
                         FROM categories
                         WHERE category_name = :category_name
                         LIMIT 1'
                    );
                    $duplicateCategory->execute([
                        'category_name' => $categoryForm['category_name']
                    ]);
                } else {
                    $duplicateCategory = $conn->prepare(
                        'SELECT id
                         FROM categories
                         WHERE category_name = :category_name
                           AND id <> :id
                         LIMIT 1'
                    );
                    $duplicateCategory->execute([
                        'category_name' => $categoryForm['category_name'],
                        'id' => $editingCategoryId
                    ]);
                }

                if ($duplicateCategory->fetchColumn() !== false) {
                    $formErrors['category_name'] = 'A category with this name already exists.';
                }
            }

            if (!$formErrors) {
                if ($editingCategoryId === null) {
                    $saveCategory = $conn->prepare(
                        'INSERT INTO categories (category_name, description, created_by)
                         VALUES (:category_name, :description, :created_by)'
                    );
                    $saveCategory->execute([
                        'category_name' => $categoryForm['category_name'],
                        'description' => $categoryForm['description'] === ''
                            ? null
                            : $categoryForm['description'],
                        'created_by' => $_SESSION['user_id']
                    ]);
                    $successMessage = 'Category created successfully.';
                } else {
                    $saveCategory = $conn->prepare(
                        'UPDATE categories
                         SET category_name = :category_name,
                             description = :description
                         WHERE id = :id'
                    );
                    $saveCategory->execute([
                        'category_name' => $categoryForm['category_name'],
                        'description' => $categoryForm['description'] === ''
                            ? null
                            : $categoryForm['description'],
                        'id' => $editingCategoryId
                    ]);
                    $successMessage = 'Category updated successfully.';
                }

                $_SESSION['category_flash'] = [
                    'type' => 'success',
                    'message' => $successMessage
                ];
                header('Location: categories.php');
                exit;
            }
        } catch (PDOException $e) {
            $mysqlErrorCode = $e->errorInfo[1] ?? null;

            if ($mysqlErrorCode === 1062) {
                $formErrors['category_name'] = 'A category with this name already exists.';
            } else {
                error_log($e->getMessage());
                $pageError = 'Unable to save the category. Please try again later.';
            }
        }
    } elseif ($action === 'toggle_status') {
        $rawCategoryId = $_POST['category_id'] ?? null;
        $validatedCategoryId = is_string($rawCategoryId) || is_int($rawCategoryId)
            ? filter_var((string) $rawCategoryId, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1]
            ])
            : false;

        if ($validatedCategoryId === false) {
            $pageError = 'The selected category is invalid.';
        } else {
            try {
                $toggleCategory = $conn->prepare(
                    "UPDATE categories
                     SET status = CASE status
                         WHEN 'active' THEN 'inactive'
                         ELSE 'active'
                     END
                     WHERE id = :id"
                );
                $toggleCategory->execute(['id' => $validatedCategoryId]);

                if ($toggleCategory->rowCount() !== 1) {
                    $pageError = 'The category could not be found.';
                } else {
                    $_SESSION['category_flash'] = [
                        'type' => 'success',
                        'message' => 'Category status updated successfully.'
                    ];
                    header('Location: categories.php');
                    exit;
                }
            } catch (PDOException $e) {
                error_log($e->getMessage());
                $pageError = 'Unable to update category status. Please try again later.';
            }
        }
    } else {
        http_response_code(400);
        $pageError = 'Invalid category action.';
    }
} elseif (isset($_GET['edit'])) {
    $rawCategoryId = $_GET['edit'];
    $validatedCategoryId = is_string($rawCategoryId)
        ? filter_var($rawCategoryId, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1]
        ])
        : false;

    if ($validatedCategoryId === false) {
        http_response_code(400);
        $pageError = 'The selected category is invalid.';
    } else {
        $editingCategoryId = (int) $validatedCategoryId;
        $editCategory = $conn->prepare(
            'SELECT category_name, description FROM categories WHERE id = :id LIMIT 1'
        );
        $editCategory->execute(['id' => $editingCategoryId]);
        $existingCategory = $editCategory->fetch(PDO::FETCH_ASSOC);

        if (!$existingCategory) {
            http_response_code(404);
            $pageError = 'The category could not be found.';
            $editingCategoryId = null;
        } else {
            $categoryForm = [
                'category_name' => $existingCategory['category_name'],
                'description' => $existingCategory['description'] ?? ''
            ];
        }
    }
}

try {
    $categoriesQuery = $conn->query(
        'SELECT c.id, c.category_name, c.description, c.status, c.created_at,
                u.name AS creator_name
         FROM categories c
         LEFT JOIN users u ON u.id = c.created_by
         ORDER BY c.category_name ASC, c.id ASC'
    );
    $categories = $categoriesQuery->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log($e->getMessage());
    http_response_code(500);
    exit('Unable to load categories. Please try again later.');
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Categories | UBMS</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: #FDF5F7;
            color: #33232A;
            font-family: Arial, Helvetica, sans-serif;
        }
        a { color: inherit; }
        .layout { min-height: 100vh; }
        .sidebar {
            position: fixed;
            inset: 0 auto 0 0;
            width: 250px;
            padding: 22px 12px;
            background: #5A1A32;
            color: #F1DDE3;
        }
        .brand {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 4px 10px 24px;
            border-bottom: 1px solid rgba(255,255,255,.12);
            text-decoration: none;
        }
        .brand img { width: 42px; height: 42px; object-fit: contain; }
        .brand strong { display: block; color: #fff; font-size: 19px; }
        .brand small { display: block; margin-top: 4px; color: #E8C9D2; font-size: 10px; }
        .nav-label {
            margin: 25px 10px 9px;
            color: #D8B3BF;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: 1.1px;
            text-transform: uppercase;
        }
        .nav-link {
            display: block;
            margin-bottom: 5px;
            padding: 12px 14px;
            border-radius: 8px;
            color: #F1DDE3;
            font-size: 13px;
            text-decoration: none;
        }
        .nav-link:hover { background: rgba(255,255,255,.10); color: #fff; }
        .nav-link.active { background: #fff; color: #5A1A32; font-weight: 700; }
        .sidebar-bottom {
            position: absolute;
            right: 12px;
            bottom: 20px;
            left: 12px;
            padding-top: 15px;
            border-top: 1px solid rgba(255,255,255,.12);
        }
        .sidebar-bottom button {
            width: 100%;
            padding: 12px 14px;
            border: 0;
            border-radius: 8px;
            background: transparent;
            color: #F1DDE3;
            cursor: pointer;
            font-size: 13px;
            text-align: left;
        }
        .sidebar-bottom button:hover { background: rgba(255,255,255,.10); }
        main { margin-left: 250px; padding: 34px; }
        .page-heading { margin: 0 0 6px; color: #5A1A32; font-size: 26px; }
        .page-description { margin: 0 0 24px; color: #756871; }
        .panel {
            margin-bottom: 22px;
            padding: 24px;
            border: 1px solid #F0DDE4;
            border-radius: 12px;
            background: #fff;
            box-shadow: 0 8px 24px rgba(63,25,40,.06);
        }
        .panel h2 { margin: 0 0 18px; color: #5A1A32; font-size: 18px; }
        .form-grid { display: grid; gap: 16px; }
        label { display: block; margin-bottom: 7px; color: #4B3440; font-size: 13px; font-weight: 700; }
        input, textarea {
            width: 100%;
            padding: 11px 12px;
            border: 1px solid #DCCAD1;
            border-radius: 7px;
            background: #fff;
            color: #33232A;
            font: inherit;
        }
        textarea { min-height: 100px; resize: vertical; }
        input:focus, textarea:focus { outline: 2px solid #C9859D; outline-offset: 1px; }
        .field-error { margin: 6px 0 0; color: #A12B40; font-size: 12px; }
        .actions { display: flex; flex-wrap: wrap; gap: 9px; align-items: center; }
        .button {
            display: inline-block;
            padding: 10px 15px;
            border: 0;
            border-radius: 7px;
            background: #742542;
            color: #fff;
            cursor: pointer;
            font: inherit;
            font-size: 13px;
            text-decoration: none;
        }
        .button:hover { background: #5A1A32; }
        .button-secondary { background: #F4E5EA; color: #5A1A32; }
        .button-secondary:hover { background: #EAD1DA; }
        .button-outline { border: 1px solid #DCCAD1; background: #fff; color: #5A1A32; }
        .button-outline:hover { background: #FDF5F7; }
        .notice { margin-bottom: 18px; padding: 12px 14px; border-radius: 8px; font-size: 14px; }
        .notice-success { background: #E7F5EC; color: #245D38; }
        .notice-error { background: #FBEAEC; color: #8C2435; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 13px 12px; border-bottom: 1px solid #F0E5E9; text-align: left; vertical-align: top; }
        th { color: #68525C; font-size: 11px; letter-spacing: .5px; text-transform: uppercase; }
        td { font-size: 13px; }
        .description { min-width: 180px; max-width: 360px; white-space: pre-wrap; overflow-wrap: anywhere; }
        .badge { display: inline-block; padding: 5px 9px; border-radius: 20px; font-size: 11px; font-weight: 700; }
        .badge-active { background: #E7F5EC; color: #245D38; }
        .badge-inactive { background: #F2E9EC; color: #705B63; }
        .row-actions { display: flex; flex-wrap: wrap; gap: 7px; align-items: center; }
        .row-actions form { margin: 0; }
        .empty-state { padding: 24px 12px; color: #756871; text-align: center; }
        @media (max-width: 760px) {
            .sidebar { position: static; width: auto; padding: 14px; }
            .sidebar-bottom { position: static; margin-top: 12px; }
            main { margin-left: 0; padding: 22px 14px; }
            .brand { padding-bottom: 14px; }
        }
    </style>
</head>
<body>
<div class="layout">
    <aside class="sidebar">
        <a class="brand" href="admin-dash.php">
            <img src="../assets/images/ku-logo.png" alt="Kathmandu University Logo">
            <span><strong>UBMS</strong><small>KU Budget Management</small></span>
        </a>
        <p class="nav-label">Main Menu</p>
        <a class="nav-link" href="admin-dash.php">Dashboard</a>
        <a class="nav-link active" href="categories.php" aria-current="page">Manage Categories</a>
        <div class="sidebar-bottom">
            <form method="post" action="../logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo categoryPageEscape($csrfToken); ?>">
                <button type="submit">Sign Out</button>
            </form>
        </div>
    </aside>

    <main>
        <h1 class="page-heading">Manage Categories</h1>
        <p class="page-description">Maintain the active categories available during account registration.</p>

        <?php if (is_array($flashMessage) && isset($flashMessage['message'])): ?>
            <div class="notice notice-success" role="status"><?php echo categoryPageEscape($flashMessage['message']); ?></div>
        <?php endif; ?>

        <?php if ($pageError !== ''): ?>
            <div class="notice notice-error" role="alert"><?php echo categoryPageEscape($pageError); ?></div>
        <?php endif; ?>

        <?php if (isset($formErrors['form'])): ?>
            <div class="notice notice-error" role="alert"><?php echo categoryPageEscape($formErrors['form']); ?></div>
        <?php endif; ?>

        <section class="panel" aria-labelledby="categoryFormHeading">
            <h2 id="categoryFormHeading"><?php echo $editingCategoryId === null ? 'Add a category' : 'Edit category'; ?></h2>
            <form method="post" action="categories.php" class="form-grid">
                <input type="hidden" name="csrf_token" value="<?php echo categoryPageEscape($csrfToken); ?>">
                <input type="hidden" name="action" value="save">
                <?php if ($editingCategoryId !== null): ?>
                    <input type="hidden" name="category_id" value="<?php echo categoryPageEscape($editingCategoryId); ?>">
                <?php endif; ?>

                <div>
                    <label for="categoryName">Category name</label>
                    <input
                        type="text"
                        id="categoryName"
                        name="category_name"
                        maxlength="150"
                        value="<?php echo categoryPageEscape($categoryForm['category_name']); ?>"
                        required
                    >
                    <?php if (isset($formErrors['category_name'])): ?>
                        <p class="field-error" role="alert"><?php echo categoryPageEscape($formErrors['category_name']); ?></p>
                    <?php endif; ?>
                </div>

                <div>
                    <label for="categoryDescription">Description <span>(optional)</span></label>
                    <textarea id="categoryDescription" name="description" maxlength="60000"><?php echo categoryPageEscape($categoryForm['description']); ?></textarea>
                    <?php if (isset($formErrors['description'])): ?>
                        <p class="field-error" role="alert"><?php echo categoryPageEscape($formErrors['description']); ?></p>
                    <?php endif; ?>
                </div>

                <div class="actions">
                    <button class="button" type="submit"><?php echo $editingCategoryId === null ? 'Add Category' : 'Save Changes'; ?></button>
                    <?php if ($editingCategoryId !== null): ?>
                        <a class="button button-secondary" href="categories.php">Cancel</a>
                    <?php endif; ?>
                </div>
            </form>
        </section>

        <section class="panel" aria-labelledby="categoryListHeading">
            <h2 id="categoryListHeading">All categories</h2>
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Name</th>
                        <th>Description</th>
                        <th>Created by</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th>Actions</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if (!$categories): ?>
                        <tr><td class="empty-state" colspan="6">No categories have been created yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($categories as $category): ?>
                            <tr>
                                <td><?php echo categoryPageEscape($category['category_name']); ?></td>
                                <td class="description"><?php echo categoryPageEscape($category['description'] ?? ''); ?></td>
                                <td><?php echo categoryPageEscape($category['creator_name'] ?? 'Unknown'); ?></td>
                                <td>
                                    <span class="badge <?php echo $category['status'] === 'active' ? 'badge-active' : 'badge-inactive'; ?>">
                                        <?php echo categoryPageEscape(ucfirst($category['status'])); ?>
                                    </span>
                                </td>
                                <td><?php echo categoryPageEscape($category['created_at']); ?></td>
                                <td>
                                    <div class="row-actions">
                                        <a class="button button-outline" href="categories.php?edit=<?php echo rawurlencode((string) $category['id']); ?>">Edit</a>
                                        <form method="post" action="categories.php">
                                            <input type="hidden" name="csrf_token" value="<?php echo categoryPageEscape($csrfToken); ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="category_id" value="<?php echo categoryPageEscape($category['id']); ?>">
                                            <button class="button button-secondary" type="submit">
                                                <?php echo $category['status'] === 'active' ? 'Deactivate' : 'Activate'; ?>
                                            </button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </main>
</div>
</body>
</html>
