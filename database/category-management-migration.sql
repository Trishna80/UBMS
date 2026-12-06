-- Add the public-registration role and category relationships without changing existing rows.

ALTER TABLE users
    MODIFY COLUMN role ENUM(
        'admin',
        'budget_officer',
        'department_head',
        'reviewer',
        'user'
    ) NOT NULL DEFAULT 'user';

CREATE TABLE categories (
    id INT(11) NOT NULL AUTO_INCREMENT,
    category_name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    created_by INT(11) NOT NULL,
    status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_name (category_name),
    KEY idx_categories_created_by (created_by),
    CONSTRAINT fk_categories_created_by
        FOREIGN KEY (created_by) REFERENCES users (id)
        ON DELETE RESTRICT
        ON UPDATE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_general_ci;

ALTER TABLE users
    ADD COLUMN category_id INT(11) NULL DEFAULT NULL AFTER department_id,
    ADD KEY idx_users_category_id (category_id),
    ADD CONSTRAINT fk_users_category
        FOREIGN KEY (category_id) REFERENCES categories (id)
        ON DELETE SET NULL
        ON UPDATE CASCADE;
