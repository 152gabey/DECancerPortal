-- Apply after migrations 10 and 12 on an existing database.
-- Back up first. Run the preflight query and resolve any mismatches before continuing.
USE decancer_portal;

SELECT d.Diagnosis_ID,
       d.Patient_ID AS Diagnosis_Patient_ID,
       d.Sample_ID,
       s.Patient_ID AS Sample_Patient_ID
FROM Diagnosis d
JOIN Samples s ON s.Sample_ID = d.Sample_ID
WHERE d.Patient_ID <> s.Patient_ID;

CREATE TABLE Diagnosis_Samples (
  Diagnosis_ID INT NOT NULL,
  Sample_ID    INT NOT NULL,
  PRIMARY KEY (Diagnosis_ID, Sample_ID),
  CONSTRAINT fk_diagnosis_samples_diagnosis FOREIGN KEY (Diagnosis_ID)
    REFERENCES Diagnosis(Diagnosis_ID) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_diagnosis_samples_sample FOREIGN KEY (Sample_ID)
    REFERENCES Samples(Sample_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  INDEX idx_diagnosis_samples_sample (Sample_ID)
) ENGINE=InnoDB;

DELIMITER //
CREATE TRIGGER trg_diagnosis_samples_patient_match_bi
BEFORE INSERT ON Diagnosis_Samples
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM Diagnosis d
    JOIN Samples s ON s.Sample_ID = NEW.Sample_ID
    WHERE d.Diagnosis_ID = NEW.Diagnosis_ID
      AND d.Patient_ID = s.Patient_ID
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Diagnosis and sample must belong to the same patient';
  END IF;
END//

CREATE TRIGGER trg_diagnosis_samples_patient_match_bu
BEFORE UPDATE ON Diagnosis_Samples
FOR EACH ROW
BEGIN
  IF NOT EXISTS (
    SELECT 1
    FROM Diagnosis d
    JOIN Samples s ON s.Sample_ID = NEW.Sample_ID
    WHERE d.Diagnosis_ID = NEW.Diagnosis_ID
      AND d.Patient_ID = s.Patient_ID
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Diagnosis and sample must belong to the same patient';
  END IF;
END//

CREATE TRIGGER trg_diagnosis_patient_match_bu
BEFORE UPDATE ON Diagnosis
FOR EACH ROW
BEGIN
  IF NEW.Patient_ID <> OLD.Patient_ID AND EXISTS (
    SELECT 1
    FROM Diagnosis_Samples ds
    JOIN Samples s ON s.Sample_ID = ds.Sample_ID
    WHERE ds.Diagnosis_ID = OLD.Diagnosis_ID
      AND s.Patient_ID <> NEW.Patient_ID
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Diagnosis patient cannot change while linked samples belong to another patient';
  END IF;
END//

CREATE TRIGGER trg_sample_patient_match_bu
BEFORE UPDATE ON Samples
FOR EACH ROW
BEGIN
  IF NEW.Patient_ID <> OLD.Patient_ID AND EXISTS (
    SELECT 1
    FROM Diagnosis_Samples ds
    JOIN Diagnosis d ON d.Diagnosis_ID = ds.Diagnosis_ID
    WHERE ds.Sample_ID = OLD.Sample_ID
      AND d.Patient_ID <> NEW.Patient_ID
  ) THEN
    SIGNAL SQLSTATE '45000'
      SET MESSAGE_TEXT = 'Sample patient cannot change while linked diagnoses belong to another patient';
  END IF;
END//
DELIMITER ;

INSERT INTO Diagnosis_Samples (Diagnosis_ID, Sample_ID)
SELECT Diagnosis_ID, Sample_ID
FROM Diagnosis
WHERE Sample_ID IS NOT NULL;

ALTER TABLE Diagnosis
  DROP FOREIGN KEY fk_diag_sample_patient;

ALTER TABLE Diagnosis
  DROP COLUMN Sample_ID;

-- Keep an index for fk_samples_patient before removing the composite index.
ALTER TABLE Samples
  ADD INDEX idx_samples_patient (Patient_ID);

ALTER TABLE Samples
  DROP INDEX uq_samples_patient_sample;
