-- Review and resolve any duplicate names before applying the unique index.
SELECT department_name, COUNT(*) AS duplicate_count
FROM departments
GROUP BY department_name
HAVING COUNT(*) > 1;

-- This does not remove or alter department records; it enforces name uniqueness.
ALTER TABLE departments
    ADD UNIQUE KEY uq_departments_name (department_name);
