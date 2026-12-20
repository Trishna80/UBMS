-- UBMS admin dashboard test fixture.
-- Adds only rows marked DBTEST-20261217. Run manually after reviewing the
-- preflight conditions; this file is not executed by the application.
-- The fixture is inserted only when there is no other active period or
-- non-fixture budget request, so the dashboard totals remain attributable.
USE ubms;

START TRANSACTION;

INSERT INTO budget_periods (
    period_name,
    start_date,
    end_date,
    total_budget,
    available_budget,
    period_status
)
SELECT
    'UBMS Dashboard Test FY2026-27 DBTEST-20261217',
    '2026-07-01',
    '2027-06-30',
    1000000.00,
    570000.00,
    'active'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1
    FROM budget_periods
    WHERE period_name = 'UBMS Dashboard Test FY2026-27 DBTEST-20261217'
      AND start_date = '2026-07-01'
      AND end_date = '2027-06-30'
      AND total_budget = 1000000.00
      AND period_status = 'active'
)
AND NOT EXISTS (
    SELECT 1 FROM budget_periods WHERE period_status = 'active'
)
AND NOT EXISTS (
    SELECT 1 FROM budget_requests
)
AND EXISTS (
    SELECT 1 FROM departments WHERE department_id = 1 AND department_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM departments WHERE department_id = 2 AND department_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM departments WHERE department_id = 3 AND department_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM users WHERE user_id = 2 AND department_id = 1 AND user_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM users WHERE user_id = 3 AND department_id = 2 AND user_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM users WHERE user_id = 4 AND department_id = 3 AND user_status = 'active'
)
AND EXISTS (
    SELECT 1 FROM users WHERE user_id = 1 AND user_role = 'admin' AND user_status = 'active'
);

SET @dashboard_test_period_id := NULL;
SELECT budget_period_id
INTO @dashboard_test_period_id
FROM budget_periods
WHERE period_name = 'UBMS Dashboard Test FY2026-27 DBTEST-20261217'
  AND start_date = '2026-07-01'
  AND end_date = '2027-06-30'
  AND total_budget = 1000000.00
  AND period_status = 'active'
  AND NOT EXISTS (
      SELECT 1
      FROM budget_periods AS other_period
      WHERE other_period.period_status = 'active'
        AND other_period.budget_period_id <> budget_periods.budget_period_id
  )
  AND NOT EXISTS (
      SELECT 1
      FROM budget_requests AS other_request
      WHERE other_request.request_code NOT IN (
          'DBTEST-20261217-SUB',
          'DBTEST-20261217-REV',
          'DBTEST-20261217-APP1',
          'DBTEST-20261217-APP2',
          'DBTEST-20261217-REJ'
      )
  )
ORDER BY budget_period_id DESC
LIMIT 1;

INSERT INTO budget_requests (
    request_code,
    request_title,
    request_description,
    request_justification,
    requested_amount,
    minimum_amount,
    funding_type,
    priority_level,
    request_status,
    department_id,
    budget_period_id,
    submitted_by,
    submitted_at
)
SELECT
    'DBTEST-20261217-SUB',
    'Dashboard test - laboratory safety supplies',
    'Test-only submitted request for dashboard rendering.',
    'Test-only fixture DBTEST-20261217.',
    125000.00,
    0.00,
    'partial',
    'critical',
    'submitted',
    d.department_id,
    @dashboard_test_period_id,
    u.user_id,
    '2026-12-10 09:00:00'
FROM departments AS d
JOIN users AS u ON u.user_id = 2
WHERE d.department_id = 1
  AND d.department_status = 'active'
  AND u.department_id = d.department_id
  AND u.user_status = 'active'
  AND @dashboard_test_period_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests WHERE request_code = 'DBTEST-20261217-SUB'
  );

INSERT INTO budget_requests (
    request_code,
    request_title,
    request_description,
    request_justification,
    requested_amount,
    minimum_amount,
    funding_type,
    priority_level,
    request_status,
    department_id,
    budget_period_id,
    submitted_by,
    submitted_at
)
SELECT
    'DBTEST-20261217-REV',
    'Dashboard test - network equipment',
    'Test-only request awaiting review for dashboard rendering.',
    'Test-only fixture DBTEST-20261217.',
    80000.00,
    0.00,
    'partial',
    'high',
    'under_review',
    d.department_id,
    @dashboard_test_period_id,
    u.user_id,
    '2026-12-11 09:00:00'
FROM departments AS d
JOIN users AS u ON u.user_id = 3
WHERE d.department_id = 2
  AND d.department_status = 'active'
  AND u.department_id = d.department_id
  AND u.user_status = 'active'
  AND @dashboard_test_period_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests WHERE request_code = 'DBTEST-20261217-REV'
  );

INSERT INTO budget_requests (
    request_code,
    request_title,
    request_description,
    request_justification,
    requested_amount,
    minimum_amount,
    funding_type,
    priority_level,
    request_status,
    department_id,
    budget_period_id,
    submitted_by,
    submitted_at
)
SELECT
    'DBTEST-20261217-APP1',
    'Dashboard test - teaching laboratory renewal',
    'Test-only approved request for dashboard rendering.',
    'Test-only fixture DBTEST-20261217.',
    250000.00,
    0.00,
    'partial',
    'medium',
    'approved',
    d.department_id,
    @dashboard_test_period_id,
    u.user_id,
    '2026-12-12 09:00:00'
FROM departments AS d
JOIN users AS u ON u.user_id = 4
WHERE d.department_id = 3
  AND d.department_status = 'active'
  AND u.department_id = d.department_id
  AND u.user_status = 'active'
  AND @dashboard_test_period_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests WHERE request_code = 'DBTEST-20261217-APP1'
  );

INSERT INTO budget_requests (
    request_code,
    request_title,
    request_description,
    request_justification,
    requested_amount,
    minimum_amount,
    funding_type,
    priority_level,
    request_status,
    department_id,
    budget_period_id,
    submitted_by,
    submitted_at
)
SELECT
    'DBTEST-20261217-APP2',
    'Dashboard test - finance systems upgrade',
    'Test-only approved request for dashboard rendering.',
    'Test-only fixture DBTEST-20261217.',
    180000.00,
    0.00,
    'partial',
    'medium',
    'approved',
    d.department_id,
    @dashboard_test_period_id,
    u.user_id,
    '2026-12-13 09:00:00'
FROM departments AS d
JOIN users AS u ON u.user_id = 2
WHERE d.department_id = 1
  AND d.department_status = 'active'
  AND u.department_id = d.department_id
  AND u.user_status = 'active'
  AND @dashboard_test_period_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests WHERE request_code = 'DBTEST-20261217-APP2'
  );

INSERT INTO budget_requests (
    request_code,
    request_title,
    request_description,
    request_justification,
    requested_amount,
    minimum_amount,
    funding_type,
    priority_level,
    request_status,
    department_id,
    budget_period_id,
    submitted_by,
    submitted_at
)
SELECT
    'DBTEST-20261217-REJ',
    'Dashboard test - office equipment',
    'Test-only rejected request for dashboard rendering.',
    'Test-only fixture DBTEST-20261217.',
    50000.00,
    0.00,
    'partial',
    'low',
    'rejected',
    d.department_id,
    @dashboard_test_period_id,
    u.user_id,
    '2026-12-14 09:00:00'
FROM departments AS d
JOIN users AS u ON u.user_id = 3
WHERE d.department_id = 2
  AND d.department_status = 'active'
  AND u.department_id = d.department_id
  AND u.user_status = 'active'
  AND @dashboard_test_period_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests WHERE request_code = 'DBTEST-20261217-REJ'
  );

INSERT INTO allocations (
    request_id,
    allocated_amount,
    allocation_status,
    allocation_method,
    allocation_notes,
    approved_by,
    approved_at
)
SELECT
    br.request_id,
    250000.00,
    'approved',
    'Dashboard test fixture',
    'TEST ONLY: DBTEST-20261217',
    1,
    '2026-12-15 09:00:00'
FROM budget_requests AS br
WHERE br.request_code = 'DBTEST-20261217-APP1'
  AND br.budget_period_id = @dashboard_test_period_id
  AND br.request_status = 'approved'
  AND EXISTS (
      SELECT 1 FROM users WHERE user_id = 1 AND user_role = 'admin' AND user_status = 'active'
  )
  AND NOT EXISTS (
      SELECT 1 FROM allocations WHERE request_id = br.request_id
  );

INSERT INTO allocations (
    request_id,
    allocated_amount,
    allocation_status,
    allocation_method,
    allocation_notes,
    approved_by,
    approved_at
)
SELECT
    br.request_id,
    180000.00,
    'finalized',
    'Dashboard test fixture',
    'TEST ONLY: DBTEST-20261217',
    1,
    '2026-12-16 09:00:00'
FROM budget_requests AS br
WHERE br.request_code = 'DBTEST-20261217-APP2'
  AND br.budget_period_id = @dashboard_test_period_id
  AND br.request_status = 'approved'
  AND EXISTS (
      SELECT 1 FROM users WHERE user_id = 1 AND user_role = 'admin' AND user_status = 'active'
  )
  AND NOT EXISTS (
      SELECT 1 FROM allocations WHERE request_id = br.request_id
  );

SELECT
    bp.period_name,
    bp.total_budget,
    bp.available_budget,
    COUNT(DISTINCT br.request_id) AS fixture_request_count,
    COALESCE(SUM(a.allocated_amount), 0.00) AS allocation_sum_check
FROM budget_periods AS bp
LEFT JOIN budget_requests AS br
    ON br.budget_period_id = bp.budget_period_id
   AND br.request_code LIKE 'DBTEST-20261217-%'
LEFT JOIN allocations AS a ON a.request_id = br.request_id
WHERE bp.budget_period_id = @dashboard_test_period_id
GROUP BY bp.budget_period_id, bp.period_name, bp.total_budget, bp.available_budget;

COMMIT;
