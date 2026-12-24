-- CO-18 Denials Viewer base query.
-- Reconstructed from interface/reports/fqhc_denials_viewer.php.
-- Uses no prepared placeholders: replace demo exclusion values if required.
-- Optional UI search/date/resolution filters are not included.
-- Status/reason/action are calculated in PHP after these rows are fetched.

SELECT
    denial_rows.*,
    timely_filing.filing_limit AS payer_filing_limit
FROM (
    SELECT
        a.pid,
        a.encounter,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        a.memo,
        a.adj_amount,
        a.pay_amount,
        a.post_time,
        a.post_date,
        NULL AS claim_version,
        NULL AS prior_submitted_claim_version,
        (
            SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
            FROM claims AS c2
            WHERE c2.patient_id = a.pid
              AND c2.encounter_id = a.encounter
              AND c2.bill_process = 2
              AND c2.payer_id = s.payer_id
            ORDER BY c2.version DESC
            LIMIT 1
        ) AS claim_submission_date,
        COALESCE(e.billing_note, '') AS encounter_billing_note,
        a.code_type,
        a.code,
        a.modifier,
        a.payer_type,
        p.fname,
        p.mname,
        p.lname,
        rp.fname AS rendering_provider_fname,
        rp.mname AS rendering_provider_mname,
        rp.lname AS rendering_provider_lname,
        COALESCE(rp.npi, '') AS rendering_provider_npi,
        e.date AS dos,
        COALESCE(
            ic.name,
            NULLIF(TRIM(ins.plan_name), ''),
            'Patient / Unknown Payer'
        ) AS payer_name,
        COALESCE(NULLIF(TRIM(ins.policy_number), ''), '') AS member_id,
        COALESCE((
            SELECT MAX(NULLIF(TRIM(a2.payer_claim_number), ''))
            FROM ar_activity AS a2
            WHERE a2.pid = a.pid
              AND a2.encounter = a.encounter
              AND COALESCE(a2.payer_type, 0) = COALESCE(a.payer_type, 0)
              AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), '') AS payer_claim_number,
        COALESCE((
            SELECT SUM(COALESCE(b2.fee, 0) * COALESCE(NULLIF(b2.units, 0), 1))
            FROM billing AS b2
            WHERE b2.pid = a.pid
              AND b2.encounter = a.encounter
              AND b2.activity = 1
        ), 0) AS total_billed_amount,
        COALESCE(fac.name, '') AS appeal_facility_name,
        COALESCE(fac.phone, '') AS appeal_contact_phone,
        COALESCE(fac.fax, '') AS appeal_contact_fax,
        s.payer_id AS payer_company_id,
        s.created_time AS session_post_time,
        CAST(a.session_id AS CHAR) AS payment_ids,
        a.sequence_no AS sort_sequence
    FROM ar_activity AS a
    LEFT JOIN patient_data AS p
        ON p.pid = a.pid
    LEFT JOIN form_encounter AS e
        ON e.pid = a.pid
       AND e.encounter = a.encounter
    LEFT JOIN facility AS fac
        ON fac.id = e.facility_id
    LEFT JOIN users AS rp
        ON rp.id = COALESCE(
            (
                SELECT NULLIF(b2.provider_id, 0)
                FROM billing AS b2
                WHERE b2.pid = a.pid
                  AND b2.encounter = a.encounter
                  AND b2.activity = 1
                  AND b2.provider_id > 0
                  AND COALESCE(b2.code_type, '') = COALESCE(a.code_type, '')
                  AND COALESCE(b2.code, '') = COALESCE(a.code, '')
                  AND COALESCE(b2.modifier, '') = COALESCE(a.modifier, '')
                ORDER BY b2.id
                LIMIT 1
            ),
            e.provider_id
        )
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
              AND (
                  ins2.date <= DATE(COALESCE(e.date, a.post_time))
                  OR ins2.date IS NULL
              )
              AND (
                  ins2.date_end >= DATE(COALESCE(e.date, a.post_time))
                  OR ins2.date_end IS NULL
              )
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
          UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER('CO-18')
          OR TRIM(COALESCE(a.reason_code, '')) = '18'
          OR UPPER(COALESCE(a.memo, '')) LIKE UPPER('%CO-18%')
      )

    UNION ALL

    SELECT
        c.patient_id AS pid,
        c.encounter_id AS encounter,
        TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)) AS denial_code,
        '' AS memo,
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
        COALESCE((
            SELECT SUM(a2.pay_amount)
            FROM ar_activity AS a2
            WHERE a2.pid = c.patient_id
              AND a2.encounter = c.encounter_id
              AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
              AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
              AND COALESCE(a2.code, '') = COALESCE(b.code, '')
              AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
              AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), 0) AS pay_amount,
        c.bill_time AS post_time,
        DATE(c.bill_time) AS post_date,
        c.version AS claim_version,
        (
            SELECT MAX(c2.version)
            FROM claims AS c2
            WHERE c2.patient_id = c.patient_id
              AND c2.encounter_id = c.encounter_id
              AND c2.version < c.version
              AND c2.bill_process = 2
        ) AS prior_submitted_claim_version,
        (
            SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
            FROM claims AS c2
            WHERE c2.patient_id = c.patient_id
              AND c2.encounter_id = c.encounter_id
              AND c2.bill_process = 2
              AND c2.payer_id = COALESCE(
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
              )
            ORDER BY c2.version DESC
            LIMIT 1
        ) AS claim_submission_date,
        COALESCE(e.billing_note, '') AS encounter_billing_note,
        b.code_type,
        b.code,
        b.modifier,
        c.payer_type,
        p.fname,
        p.mname,
        p.lname,
        rp.fname AS rendering_provider_fname,
        rp.mname AS rendering_provider_mname,
        rp.lname AS rendering_provider_lname,
        COALESCE(rp.npi, '') AS rendering_provider_npi,
        e.date AS dos,
        COALESCE(ic.name, 'Patient / Unknown Payer') AS payer_name,
        COALESCE((
            SELECT NULLIF(TRIM(ins2.policy_number), '')
            FROM insurance_data AS ins2
            WHERE ins2.pid = c.patient_id
              AND ins2.provider = CAST(COALESCE(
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
              ) AS CHAR)
              AND ins2.type = CASE c.payer_type
                  WHEN 1 THEN 'primary'
                  WHEN 2 THEN 'secondary'
                  WHEN 3 THEN 'tertiary'
                  ELSE ins2.type
              END
              AND (
                  ins2.date <= DATE(COALESCE(e.date, c.bill_time))
                  OR ins2.date IS NULL
              )
              AND (
                  ins2.date_end >= DATE(COALESCE(e.date, c.bill_time))
                  OR ins2.date_end IS NULL
              )
            ORDER BY ins2.date DESC, ins2.id DESC
            LIMIT 1
        ), '') AS member_id,
        COALESCE((
            SELECT MAX(NULLIF(TRIM(a2.payer_claim_number), ''))
            FROM ar_activity AS a2
            WHERE a2.pid = c.patient_id
              AND a2.encounter = c.encounter_id
              AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
              AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), '') AS payer_claim_number,
        COALESCE((
            SELECT SUM(COALESCE(b2.fee, 0) * COALESCE(NULLIF(b2.units, 0), 1))
            FROM billing AS b2
            WHERE b2.pid = c.patient_id
              AND b2.encounter = c.encounter_id
              AND b2.activity = 1
        ), 0) AS total_billed_amount,
        COALESCE(fac.name, '') AS appeal_facility_name,
        COALESCE(fac.phone, '') AS appeal_contact_phone,
        COALESCE(fac.fax, '') AS appeal_contact_fax,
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
        ) AS payer_company_id,
        c.bill_time AS session_post_time,
        (
            SELECT GROUP_CONCAT(
                DISTINCT a2.session_id
                ORDER BY a2.post_time DESC
                SEPARATOR ','
            )
            FROM ar_activity AS a2
            WHERE a2.pid = c.patient_id
              AND a2.encounter = c.encounter_id
              AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
              AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
              AND COALESCE(a2.code, '') = COALESCE(b.code, '')
              AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
              AND (a2.deleted IS NULL OR a2.deleted = 0)
              AND (
                  COALESCE(a2.pay_amount, 0) <> 0
                  OR COALESCE(a2.adj_amount, 0) <> 0
              )
        ) AS payment_ids,
        c.version AS sort_sequence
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
    LEFT JOIN facility AS fac
        ON fac.id = e.facility_id
    LEFT JOIN users AS rp
        ON rp.id = COALESCE(NULLIF(b.provider_id, 0), e.provider_id)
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
          UPPER(REPLACE(TRIM(COALESCE(
              NULLIF(c.process_file, ''),
              b.process_file
          )), '_', '-'))
              REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
          OR UPPER(TRIM(COALESCE(
              NULLIF(c.process_file, ''),
              b.process_file
          ))) = '18'
      )
) AS denial_rows
LEFT JOIN insurance_timely_filing AS timely_filing
    ON timely_filing.insurance_company_id = denial_rows.payer_company_id
WHERE NOT (
    denial_rows.encounter IN (440998, 457322, 444905, 786834, 414348, 704545)
    AND (
        UPPER(REPLACE(TRIM(COALESCE(denial_rows.denial_code, '')), '_', '-'))
            REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
        OR UPPER(TRIM(COALESCE(denial_rows.denial_code, ''))) = '18'
    )
)
ORDER BY
    DATE_FORMAT(denial_rows.dos, '%m-%d') ASC,
    denial_rows.pid,
    denial_rows.encounter,
    denial_rows.sort_sequence;
