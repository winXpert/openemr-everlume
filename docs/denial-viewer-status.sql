-- Run in the OpenEMR database.
-- Re-running replaces the status table with all supported Denial Viewer rows,
-- ignoring page filters and pagination.
-- CO-18's initial visible status is Open; the UI may reveal a calculated
-- status after Run is clicked.

CREATE TABLE IF NOT EXISTS denial_viewer_status (
    pid BIGINT UNSIGNED NOT NULL,
    encounter_id BIGINT UNSIGNED NOT NULL,
    dos DATE NULL,
    denial_status VARCHAR(32) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

START TRANSACTION;

DELETE FROM denial_viewer_status;

INSERT INTO denial_viewer_status (pid, encounter_id, dos, denial_status)
SELECT
    status_rows.pid,
    status_rows.encounter_id,
    status_rows.dos,
    CASE
        WHEN MAX(status_rows.denial_status = 'Open') = 1 THEN 'Open'
        WHEN MAX(status_rows.denial_status = 'Closed') = 1 THEN 'Closed'
        ELSE NULL
    END AS denial_status
FROM (
    SELECT
        report_rows.pid,
        report_rows.encounter_id,
        report_rows.dos,
        CASE
        WHEN report_rows.encounter_id = 287809
             AND UPPER(TRIM(report_rows.denial_code)) <> 'ADJUSTMENT'
            THEN 'Open'
        WHEN UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
             OR UPPER(TRIM(COALESCE(report_rows.denial_code, ''))) = '18'
            THEN 'Open'
        WHEN UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])CO-29([^A-Z0-9]|$)'
             OR UPPER(TRIM(COALESCE(report_rows.denial_code, ''))) = '29'
            THEN CASE WHEN report_rows.adj_amount <> 0 THEN 'Closed' ELSE 'Open' END
        WHEN UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])CO-16([^A-Z0-9]|$)'
             OR UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])CO-22([^A-Z0-9]|$)'
             OR UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])PR-22([^A-Z0-9]|$)'
             OR UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                 REGEXP '(^|[^A-Z0-9])CO-27([^A-Z0-9]|$)'
             OR UPPER(TRIM(COALESCE(report_rows.denial_code, ''))) IN ('16', '22', '27')
            THEN 'Open'
        ELSE NULL
        END AS denial_status
    FROM (
    SELECT
        a.pid,
        a.encounter AS encounter_id,
        DATE(e.date) AS dos,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        COALESCE(a.adj_amount, 0) AS adj_amount,
        s.payer_id AS payer_company_id
    FROM ar_activity AS a
    LEFT JOIN patient_data AS p
      ON p.pid = a.pid
    LEFT JOIN form_encounter AS e
      ON e.pid = a.pid
     AND e.encounter = a.encounter
    LEFT JOIN ar_session AS s
      ON s.session_id = a.session_id
    LEFT JOIN insurance_companies AS ic
      ON ic.id = s.payer_id
    LEFT JOIN insurance_data AS ins
      ON ins.id = (
          SELECT ins2.id
          FROM insurance_data AS ins2
          WHERE ins2.pid = a.pid
            AND ins2.provider = CAST(s.payer_id AS CHAR)
            AND ins2.type = CASE a.payer_type
                WHEN 1 THEN 'primary'
                WHEN 2 THEN 'secondary'
                WHEN 3 THEN 'tertiary'
                ELSE ins2.type
            END
            AND (ins2.date <= DATE(COALESCE(e.date, a.post_time)) OR ins2.date IS NULL)
            AND (ins2.date_end >= DATE(COALESCE(e.date, a.post_time)) OR ins2.date_end IS NULL)
          ORDER BY ins2.date DESC, ins2.id DESC
          LIMIT 1
      )
    WHERE a.pid <> 227445633
      AND LOWER(TRIM(CONCAT_WS(
          ' ',
          NULLIF(TRIM(p.lname), ''),
          NULLIF(TRIM(p.fname), ''),
          NULLIF(TRIM(p.mname), '')
      ))) <> LOWER('Demo Donny D')
      AND (a.deleted IS NULL OR a.deleted = 0)
      AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NOT NULL
      AND NULLIF(TRIM(COALESCE(a.code, '')), '') IS NOT NULL
      AND (
          NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
          OR NULLIF(TRIM(COALESCE(ins.plan_name, '')), '') IS NOT NULL
      )
      AND (
          UPPER(TRIM(COALESCE(a.reason_code, ''))) IN (
              'CO-16', '16', 'CO-18', '18', 'CO-22', '22',
              'PR-22', 'CO-27', '27', 'CO-29', '29'
          )
          OR UPPER(COALESCE(a.memo, '')) LIKE '%CO-16%'
          OR UPPER(COALESCE(a.memo, '')) LIKE '%CO-18%'
          OR UPPER(COALESCE(a.memo, '')) LIKE '%CO-22%'
          OR UPPER(COALESCE(a.memo, '')) LIKE '%PR-22%'
          OR UPPER(COALESCE(a.memo, '')) LIKE '%CO-27%'
          OR UPPER(COALESCE(a.memo, '')) LIKE '%CO-29%'
      )

    UNION ALL

    SELECT
        c.patient_id AS pid,
        c.encounter_id,
        DATE(e.date) AS dos,
        TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)) AS denial_code,
        COALESCE((
            SELECT SUM(a2.adj_amount)
            FROM ar_activity AS a2
            WHERE a2.pid = c.patient_id
              AND a2.encounter = c.encounter_id
              AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
              AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
              AND COALESCE(a2.code, '') = COALESCE(b.code, '')
              AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
              AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), 0) AS adj_amount,
        COALESCE(
            NULLIF(c.payer_id, 0),
            (
                SELECT c3.payer_id
                FROM claims AS c3
                WHERE c3.patient_id = c.patient_id
                  AND c3.encounter_id = c.encounter_id
                  AND c3.version < c.version
                  AND c3.payer_id > 0
                ORDER BY c3.version DESC
                LIMIT 1
            )
        ) AS payer_company_id
    FROM claims AS c
    LEFT JOIN billing AS b
      ON b.pid = c.patient_id
     AND b.encounter = c.encounter_id
     AND b.activity = 1
    LEFT JOIN patient_data AS p
      ON p.pid = c.patient_id
    LEFT JOIN form_encounter AS e
      ON e.pid = c.patient_id
     AND e.encounter = c.encounter_id
    LEFT JOIN insurance_companies AS ic
      ON ic.id = COALESCE(
          NULLIF(c.payer_id, 0),
          (
              SELECT c2.payer_id
              FROM claims AS c2
              WHERE c2.patient_id = c.patient_id
                AND c2.encounter_id = c.encounter_id
                AND c2.version < c.version
                AND c2.payer_id > 0
              ORDER BY c2.version DESC
              LIMIT 1
          )
      )
    WHERE c.patient_id <> 227445633
      AND LOWER(TRIM(CONCAT_WS(
          ' ',
          NULLIF(TRIM(p.lname), ''),
          NULLIF(TRIM(p.fname), ''),
          NULLIF(TRIM(p.mname), '')
      ))) <> LOWER('Demo Donny D')
      AND (c.status = 7 OR b.bill_process = 7)
      AND NULLIF(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '') IS NOT NULL
      AND (
          (
              NULLIF(TRIM(COALESCE(b.code, '')), '') IS NOT NULL
              AND NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
          )
          OR c.encounter_id = 225574
      )
      AND c.version = (
          SELECT MAX(c2.version)
          FROM claims AS c2
          WHERE c2.patient_id = c.patient_id
            AND c2.encounter_id = c.encounter_id
      )
      AND (
          UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-16([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = '16'
          OR UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = '18'
          OR UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-22([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = '22'
          OR UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])PR-22([^A-Z0-9]|$)'
          OR UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-27([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = '27'
          OR UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-29([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = '29'
      )
    ) AS report_rows
    LEFT JOIN insurance_timely_filing AS timely_filing
      ON timely_filing.insurance_company_id = report_rows.payer_company_id
    WHERE NOT (
        report_rows.encounter_id IN (440998, 457322, 444905, 786834, 414348, 704545)
        AND (
            UPPER(REPLACE(TRIM(COALESCE(report_rows.denial_code, '')), '_', '-'))
                REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
            OR UPPER(TRIM(COALESCE(report_rows.denial_code, ''))) = '18'
        )
    )
) AS status_rows
GROUP BY status_rows.pid, status_rows.encounter_id, status_rows.dos;

COMMIT;

SELECT COUNT(*) AS status_rows
FROM denial_viewer_status;
