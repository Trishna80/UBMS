<?php
if (!defined('UBMS_USER_MANAGEMENT_PAGE')) {
    http_response_code(404);
    exit;
}
?>
            <section id="departmentsPanel" role="tabpanel" aria-labelledby="departmentsTab" <?php echo $activeTab === 'departments' ? '' : 'hidden'; ?>>
                <div class="departments-intro">
                    <div>
                        <h2>Department Management</h2>
                        <p>Manage university departments, department information, and department status.</p>
                    </div>
                    <button class="button" id="addDepartmentButton" type="button">Add Department</button>
                </div>

                <section class="department-summary-grid" aria-label="Department statistics">
                    <article class="summary-card"><span>Total Departments</span><strong><?php echo (int) $departmentSummary['total_departments']; ?></strong></article>
                    <article class="summary-card"><span>Active Departments</span><strong><?php echo (int) $departmentSummary['active_departments']; ?></strong></article>
                    <article class="summary-card"><span>Inactive Departments</span><strong><?php echo (int) $departmentSummary['inactive_departments']; ?></strong></article>
                </section>

                <section class="panel" aria-label="Search and filter departments">
                    <form method="get" action="user-management.php" class="department-filters">
                        <input type="hidden" name="tab" value="departments">
                        <div>
                            <label for="departmentSearch">Search department name or code</label>
                            <input id="departmentSearch" type="search" name="department_search" maxlength="100"
                                value="<?php echo userManagementEscape($departmentSearch); ?>" placeholder="Search departments">
                        </div>
                        <div>
                            <label for="departmentStatusFilter">Department Status</label>
                            <select id="departmentStatusFilter" name="department_status">
                                <option value="">All Statuses</option>
                                <?php foreach ($departmentStatuses as $statusValue => $statusLabel): ?>
                                    <option value="<?php echo userManagementEscape($statusValue); ?>" <?php echo $departmentFilterStatus === $statusValue ? 'selected' : ''; ?>><?php echo userManagementEscape($statusLabel); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="department-filter-actions">
                            <button class="button" type="submit">Apply Filters</button>
                            <a class="button button-secondary" href="user-management.php?tab=departments">Clear Filters</a>
                        </div>
                    </form>
                </section>

                <section class="panel table-panel" aria-label="University departments">
                    <div class="table-heading">
                        <div>
                            <h3>Departments</h3>
                            <p><?php echo $filteredDepartmentCount; ?> matching department<?php echo $filteredDepartmentCount === 1 ? '' : 's'; ?></p>
                        </div>
                    </div>
                    <div class="table-wrap">
                        <table class="department-table">
                            <thead>
                            <tr>
                                <th>Department ID</th><th>Department Name</th><th>Department Code</th>
                                <th>Department Head</th><th>Description</th><th>Status</th>
                                <th>Created Date</th><th>Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if (!$departmentRows): ?>
                                <tr><td class="empty-state" colspan="8">No departments match the selected search and filters.</td></tr>
                            <?php else: ?>
                                <?php foreach ($departmentRows as $department): ?>
                                    <?php
                                    $departmentDescription = (string) ($department['department_description'] ?? '');
                                    $departmentStatus = (string) $department['department_status'];
                                    $departmentHeadName = $department['department_head_name'] ?? 'Not assigned';
                                    $descriptionPreview = userManagementPreview($departmentDescription);
                                    ?>
                                    <tr class="<?php echo $departmentStatus === 'inactive' ? 'department-inactive-row' : ''; ?>">
                                        <td>#<?php echo (int) $department['department_id']; ?></td>
                                        <td class="user-name"><?php echo userManagementEscape($department['department_name']); ?></td>
                                        <td><?php echo userManagementEscape($department['department_code']); ?></td>
                                        <td><?php echo userManagementEscape($departmentHeadName); ?></td>
                                        <td>
                                            <span class="department-description" title="<?php echo userManagementEscape($departmentDescription !== '' ? $departmentDescription : 'Not provided'); ?>">
                                                <?php echo userManagementEscape($departmentDescription === ''
                                                    ? 'Not provided'
                                                    : $descriptionPreview . (userManagementPreviewIsTruncated($departmentDescription) ? '…' : '')); ?>
                                            </span>
                                        </td>
                                        <td><span class="badge <?php echo $departmentStatus === 'active' ? 'status-active' : 'status-inactive-department'; ?>"><?php echo userManagementEscape($departmentStatuses[$departmentStatus] ?? 'Unknown'); ?></span></td>
                                        <td><?php echo userManagementEscape($department['created_at'] ? date('Y-m-d', strtotime((string) $department['created_at'])) : '—'); ?></td>
                                        <td class="action-cell">
                                            <details class="action-menu">
                                                <summary aria-label="Actions for <?php echo userManagementEscape($department['department_name']); ?>">⋮</summary>
                                                <div class="action-menu-items">
                                                    <button class="view-department" type="button"
                                                        data-id="<?php echo (int) $department['department_id']; ?>"
                                                        data-name="<?php echo userManagementEscape($department['department_name']); ?>"
                                                        data-code="<?php echo userManagementEscape($department['department_code']); ?>"
                                                        data-description="<?php echo userManagementEscape($departmentDescription); ?>"
                                                        data-head-id="<?php echo userManagementEscape($department['department_head_id'] ?? ''); ?>"
                                                        data-head="<?php echo userManagementEscape($departmentHeadName); ?>"
                                                        data-status="<?php echo userManagementEscape($departmentStatus); ?>"
                                                        data-created="<?php echo userManagementEscape($department['created_at'] ?? '—'); ?>"
                                                        data-updated="<?php echo userManagementEscape($department['updated_at'] ?? '—'); ?>"
                                                        data-user-count="<?php echo (int) $department['user_count']; ?>">View Details</button>
                                                    <button class="edit-department" type="button"
                                                        data-id="<?php echo (int) $department['department_id']; ?>"
                                                        data-name="<?php echo userManagementEscape($department['department_name']); ?>"
                                                        data-code="<?php echo userManagementEscape($department['department_code']); ?>"
                                                        data-description="<?php echo userManagementEscape($departmentDescription); ?>"
                                                        data-head-id="<?php echo userManagementEscape($department['department_head_id'] ?? ''); ?>"
                                                        data-head="<?php echo userManagementEscape($departmentHeadName); ?>"
                                                        data-head-active="<?php echo in_array((int) ($department['department_head_id'] ?? 0), array_map('intval', array_column($departmentHeads, 'user_id')), true) ? '1' : '0'; ?>"
                                                        data-status="<?php echo userManagementEscape($departmentStatus); ?>">Edit Department</button>
                                                    <button class="change-department-status" type="button"
                                                        data-id="<?php echo (int) $department['department_id']; ?>"
                                                        data-name="<?php echo userManagementEscape($department['department_name']); ?>"
                                                        data-status="<?php echo userManagementEscape($departmentStatus); ?>">
                                                        <?php echo $departmentStatus === 'active' ? 'Deactivate Department' : 'Activate Department'; ?>
                                                    </button>
                                                </div>
                                            </details>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <div class="pagination department-pagination">
                        <span>Page <?php echo $departmentCurrentPage; ?> of <?php echo $departmentPageCount; ?></span>
                        <nav class="pagination-links" aria-label="Department table pages">
                            <?php if ($departmentCurrentPage > 1): ?>
                                <a href="<?php echo userManagementEscape($departmentPageUrl($departmentCurrentPage - 1)); ?>" aria-label="Previous page">‹</a>
                            <?php endif; ?>
                            <?php
                            $firstDepartmentPage = max(1, $departmentCurrentPage - 2);
                            $lastDepartmentPage = min($departmentPageCount, $departmentCurrentPage + 2);
                            for ($departmentPageNumber = $firstDepartmentPage; $departmentPageNumber <= $lastDepartmentPage; $departmentPageNumber++):
                            ?>
                                <?php if ($departmentPageNumber === $departmentCurrentPage): ?>
                                    <span class="current" aria-current="page"><?php echo $departmentPageNumber; ?></span>
                                <?php else: ?>
                                    <a href="<?php echo userManagementEscape($departmentPageUrl($departmentPageNumber)); ?>"><?php echo $departmentPageNumber; ?></a>
                                <?php endif; ?>
                            <?php endfor; ?>
                            <?php if ($departmentCurrentPage < $departmentPageCount): ?>
                                <a href="<?php echo userManagementEscape($departmentPageUrl($departmentCurrentPage + 1)); ?>" aria-label="Next page">›</a>
                            <?php endif; ?>
                        </nav>
                    </div>
                </section>
            </section>

<dialog id="departmentFormDialog" aria-labelledby="departmentFormTitle">
    <form method="post" action="user-management.php?tab=departments" id="departmentForm">
        <div class="dialog-header">
            <h3 id="departmentFormTitle">Add Department</h3>
            <button class="button button-secondary dialog-close" type="button">Close</button>
        </div>
        <div class="dialog-body">
            <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="save_department">
            <input type="hidden" id="departmentFormId" name="department_id" value="<?php echo userManagementEscape($submittedDepartment['department_id'] ?? ''); ?>">
            <?php if ($submittedDepartment !== null && $departmentErrors): ?>
                <p class="form-error" id="departmentFormError" role="alert"><?php echo userManagementEscape(implode(' ', $departmentErrors)); ?></p>
            <?php else: ?>
                <p class="form-error" id="departmentFormError" role="alert" hidden></p>
            <?php endif; ?>
            <div><label for="departmentNameInput">Department Name</label><input id="departmentNameInput" name="department_name" maxlength="150" required value="<?php echo userManagementEscape($submittedDepartment['department_name'] ?? ''); ?>"></div>
            <div><label for="departmentCodeInput">Department Code</label><input id="departmentCodeInput" name="department_code" maxlength="30" required value="<?php echo userManagementEscape($submittedDepartment['department_code'] ?? ''); ?>"></div>
            <div><label for="departmentDescriptionInput">Department Description</label><textarea id="departmentDescriptionInput" name="department_description" maxlength="65535"><?php echo userManagementEscape($submittedDepartment['department_description'] ?? ''); ?></textarea></div>
            <div>
                <label for="departmentHeadInput">Department Head</label>
                <select id="departmentHeadInput" name="department_head_id">
                    <option value="">Not assigned</option>
                    <?php foreach ($departmentHeads as $head): ?>
                        <option value="<?php echo (int) $head['user_id']; ?>" <?php echo ($submittedDepartment['department_head_id'] ?? '') === (string) $head['user_id'] ? 'selected' : ''; ?>><?php echo userManagementEscape($head['user_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="departmentFormStatus">Department Status</label>
                <select id="departmentFormStatus" name="department_status" required>
                    <?php foreach ($departmentStatuses as $statusValue => $statusLabel): ?>
                        <option value="<?php echo userManagementEscape($statusValue); ?>" <?php echo ($submittedDepartment['department_status'] ?? 'active') === $statusValue ? 'selected' : ''; ?>><?php echo userManagementEscape($statusLabel); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="dialog-footer">
            <button class="button button-secondary dialog-close" type="button">Cancel</button>
            <button class="button" type="submit">Save Department</button>
        </div>
    </form>
</dialog>

<dialog id="departmentDetailsDialog" aria-labelledby="departmentDetailsTitle">
    <div class="dialog-header">
        <h3 id="departmentDetailsTitle">Department Details</h3>
        <button class="button button-secondary dialog-close" type="button">Close</button>
    </div>
    <div class="dialog-body detail-grid" id="departmentDetailsContent">
        <div class="detail-item"><span>Department ID</span><strong data-department-detail="id"></strong></div>
        <div class="detail-item"><span>Department Name</span><strong data-department-detail="name"></strong></div>
        <div class="detail-item"><span>Department Code</span><strong data-department-detail="code"></strong></div>
        <div class="detail-item"><span>Department Head</span><strong data-department-detail="head"></strong></div>
        <div class="detail-item"><span>Department Status</span><strong data-department-detail="status"></strong></div>
        <div class="detail-item"><span>Users Assigned</span><strong data-department-detail="user-count"></strong></div>
        <div class="detail-item"><span>Created Date</span><strong data-department-detail="created"></strong></div>
        <div class="detail-item"><span>Last Updated Date</span><strong data-department-detail="updated"></strong></div>
        <div class="detail-item department-detail-description"><span>Department Description</span><strong data-department-detail="description"></strong></div>
    </div>
    <div class="dialog-footer"><button class="button dialog-close" type="button">Done</button></div>
</dialog>

<dialog id="departmentStatusDialog" aria-labelledby="departmentStatusDialogTitle">
    <form method="post" action="user-management.php?tab=departments" id="departmentStatusForm">
        <div class="dialog-header">
            <h3 id="departmentStatusDialogTitle">Change Department Status</h3>
            <button class="button button-secondary dialog-close" type="button">Close</button>
        </div>
        <div class="dialog-body">
            <input type="hidden" name="csrf_token" value="<?php echo userManagementEscape($csrfToken); ?>">
            <input type="hidden" name="action" value="change_department_status">
            <input type="hidden" id="departmentStatusId" name="department_id">
            <input type="hidden" id="departmentStatusValue" name="department_status">
            <p id="departmentStatusConfirmation"></p>
        </div>
        <div class="dialog-footer">
            <button class="button button-secondary dialog-close" type="button">Cancel</button>
            <button class="button" type="submit">Confirm Status Change</button>
        </div>
    </form>
</dialog>


