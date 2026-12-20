-- Removes only the DBTEST-20261217 fixture records.
-- Requests with application-created dependent records are intentionally kept.
USE ubms;

START TRANSACTION;

SET @dashboard_test_period_id := NULL;
SELECT budget_period_id
INTO @dashboard_test_period_id
FROM budget_periods
WHERE period_name = 'UBMS Dashboard Test FY2026-27 DBTEST-20261217'
  AND start_date = '2026-07-01'
  AND end_date = '2027-06-30'
  AND total_budget = 1000000.00
ORDER BY budget_period_id DESC
LIMIT 1;

DELETE a
FROM allocations AS a
INNER JOIN budget_requests AS br ON br.request_id = a.request_id
WHERE br.budget_period_id = @dashboard_test_period_id
  AND br.request_code IN (
      'DBTEST-20261217-SUB',
      'DBTEST-20261217-REV',
      'DBTEST-20261217-APP1',
      'DBTEST-20261217-APP2',
      'DBTEST-20261217-REJ'
  );

DELETE br
FROM budget_requests AS br
WHERE br.budget_period_id = @dashboard_test_period_id
  AND br.request_code IN (
      'DBTEST-20261217-SUB',
      'DBTEST-20261217-REV',
      'DBTEST-20261217-APP1',
      'DBTEST-20261217-APP2',
      'DBTEST-20261217-REJ'
  )
  AND NOT EXISTS (
      SELECT 1 FROM request_documents AS rd WHERE rd.request_id = br.request_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM approval_history AS ah WHERE ah.request_id = br.request_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM request_scores AS rs WHERE rs.request_id = br.request_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM simulation_allocations AS sa WHERE sa.request_id = br.request_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM allocations AS a WHERE a.request_id = br.request_id
  );

DELETE bp
FROM budget_periods AS bp
WHERE bp.budget_period_id = @dashboard_test_period_id
  AND bp.period_name = 'UBMS Dashboard Test FY2026-27 DBTEST-20261217'
  AND bp.start_date = '2026-07-01'
  AND bp.end_date = '2027-06-30'
  AND bp.total_budget = 1000000.00
  AND bp.available_budget = 570000.00
  AND bp.period_status = 'active'
  AND NOT EXISTS (
      SELECT 1 FROM budget_requests AS br WHERE br.budget_period_id = bp.budget_period_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM ahp_comparisons AS ac WHERE ac.budget_period_id = bp.budget_period_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM criterion_weights AS cw WHERE cw.budget_period_id = bp.budget_period_id
  )
  AND NOT EXISTS (
      SELECT 1 FROM simulation_runs AS sr WHERE sr.budget_period_id = bp.budget_period_id
  );

SELECT
    (SELECT COUNT(*) FROM budget_requests
     WHERE request_code IN (
         'DBTEST-20261217-SUB',
         'DBTEST-20261217-REV',
         'DBTEST-20261217-APP1',
         'DBTEST-20261217-APP2',
         'DBTEST-20261217-REJ'
     )) AS remaining_fixture_requests,
    (SELECT COUNT(*) FROM budget_periods
     WHERE period_name = 'UBMS Dashboard Test FY2026-27 DBTEST-20261217'
       AND start_date = '2026-07-01'
       AND end_date = '2027-06-30'
       AND total_budget = 1000000.00) AS remaining_fixture_periods;

COMMIT;
