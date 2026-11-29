-- Before applying this migration, run the preflight query below separately.
-- Resolve missing dates, dates before birth, or stored-age mismatches first.
USE decancer_portal;

SELECT s.Sample_ID,
       s.Patient_ID,
       p.Date_of_Birth,
       s.Collection_Date,
       s.Age_At_Collection AS Stored_Age,
       TIMESTAMPDIFF(YEAR, p.Date_of_Birth, s.Collection_Date) AS Calculated_Age
FROM Samples s
JOIN Patients p ON p.Patient_ID = s.Patient_ID
WHERE s.Collection_Date IS NULL
   OR s.Collection_Date < p.Date_of_Birth
   OR s.Age_At_Collection <>
      TIMESTAMPDIFF(YEAR, p.Date_of_Birth, s.Collection_Date);

-- Collection date and date of birth become the source for calculating age.
ALTER TABLE Samples
  MODIFY COLUMN Collection_Date DATE NOT NULL,
  DROP CHECK chk_samples_age,
  DROP COLUMN Age_At_Collection;
