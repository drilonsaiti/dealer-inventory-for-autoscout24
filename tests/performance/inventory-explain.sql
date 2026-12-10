-- MySQL 8 / MariaDB. Run every statement in one session on a test installation.
-- Change wp_dinv_vehicles below if the installation uses another table prefix.
-- Only the temporary table receives data. It disappears when the session closes.
CREATE TEMPORARY TABLE dinv_measurement_vehicles LIKE wp_dinv_vehicles;
INSERT INTO dinv_measurement_vehicles
    (connection_id, external_id, make_key, make_name, model_key, model_name,
     version_full_name, teaser, price, mileage, fuel_type, body_type,
     status, created_at, updated_at, synced_at)
WITH digits(n) AS (
    SELECT 0 UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
    UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9
), stock(id) AS (
    SELECT 1 + a.n + 10*b.n + 100*c.n + 1000*d.n
    FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d WHERE d.n < 5
)
SELECT 'default', id, CONCAT('make-', MOD(id, 23)), CONCAT('Make ', MOD(id, 23)),
       CONCAT('model-', MOD(id, 47)), CONCAT('Model ', MOD(id, 47)),
       IF(MOD(id, 9)=0, 'Touring', 'Standard'), 'Dealer stock',
       IF(MOD(id, 83)=0, NULL, 7500 + MOD(id*331, 70000)), MOD(id*271, 180000),
       ELT(1+MOD(id,3), 'petrol','diesel','electric'), ELT(1+MOD(id,2),'suv','estate'),
       IF(MOD(id,17)=0,'inactive','active'), '2026-01-01','2026-01-01','2026-01-01'
FROM stock;
SELECT COUNT(*) AS seeded_rows FROM dinv_measurement_vehicles;

-- Card page, including the real projection and null-last price ordering.
EXPLAIN SELECT external_id, make_name, model_name, version_full_name, teaser, price,
       previous_price, mileage, first_registration_date, first_registration_year,
       fuel_type, transmission_type, drive_type, condition_type, horse_power, kilo_watts,
       consumption_combined, range_km, image_url, leasing_monthly_rate, has_warranty,
       body_type, images_json
FROM dinv_measurement_vehicles
WHERE connection_id='default' AND status='active' AND make_key='make-1'
ORDER BY price IS NULL, price ASC, external_id DESC LIMIT 12 OFFSET 12;

-- Count for a filtered numbered page.
EXPLAIN SELECT COUNT(*) FROM dinv_measurement_vehicles
WHERE connection_id='default' AND status='active' AND make_key='make-1';

-- Make/model facets and fuel choices for the same substring search.
EXPLAIN SELECT make_key, model_key, COUNT(*) AS count FROM dinv_measurement_vehicles
WHERE connection_id='default' AND status='active'
  AND (version_full_name LIKE '%Touring%' OR teaser LIKE '%Touring%')
GROUP BY make_key, model_key;

EXPLAIN SELECT fuel_type AS value, COUNT(*) AS count FROM dinv_measurement_vehicles
WHERE connection_id='default' AND status='active'
  AND (version_full_name LIKE '%Touring%' OR teaser LIKE '%Touring%') AND fuel_type<>''
GROUP BY fuel_type;
