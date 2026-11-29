-- ============================================================
-- Cancer Type Prediction System - database schema (MySQL 8.0.16+)
-- 14 tables, InnoDB, utf8mb4
-- All patient names, photos, dates of birth and countries are synthetic.
-- ============================================================

DROP DATABASE IF EXISTS decancer_portal;
CREATE DATABASE decancer_portal
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE decancer_portal;

-- ------------------------------------------------------------
-- 1a. Sex_Types (lookup table)
-- ------------------------------------------------------------
CREATE TABLE Sex_Types (
  Sex_Type_ID INT AUTO_INCREMENT PRIMARY KEY,
  Sex_Name    VARCHAR(50) NOT NULL,
  CONSTRAINT uq_sex_name UNIQUE (Sex_Name)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 1b. Race_Types (lookup table)
-- ------------------------------------------------------------
CREATE TABLE Race_Types (
  Race_Type_ID INT AUTO_INCREMENT PRIMARY KEY,
  Race_Name    VARCHAR(100) NOT NULL,
  CONSTRAINT uq_race_name UNIQUE (Race_Name)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 1. Patients
-- ------------------------------------------------------------
CREATE TABLE Patients (
  Patient_ID     INT AUTO_INCREMENT PRIMARY KEY,
  FirstName      VARCHAR(50)  NOT NULL,
  LastName       VARCHAR(50)  NOT NULL,
  Date_of_Birth  DATE         NOT NULL,
  Sex_Type_ID    INT          NOT NULL,
  Race_Type_ID   INT          NOT NULL,
  Country        VARCHAR(60)  NULL,
  Photo          VARCHAR(255) NULL,            -- file path, not the image itself
  Created_Date   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_patients_sex FOREIGN KEY (Sex_Type_ID)
    REFERENCES Sex_Types(Sex_Type_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_patients_race FOREIGN KEY (Race_Type_ID)
    REFERENCES Race_Types(Race_Type_ID) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 2. Cancer_Types
-- ------------------------------------------------------------
CREATE TABLE Cancer_Types (
  Cancer_ID      INT AUTO_INCREMENT PRIMARY KEY,
  Cancer_Code    VARCHAR(20) NOT NULL,        -- equals the model output key, e.g. 'Breast'
  Cancer_Name    VARCHAR(60) NOT NULL,
  is_cancer_free TINYINT(1)  NOT NULL DEFAULT 0,
  Description    TEXT        NULL,
  CONSTRAINT uq_cancer_code UNIQUE (Cancer_Code),
  CONSTRAINT chk_cancer_free CHECK (is_cancer_free IN (0,1))
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 3. Users
-- ------------------------------------------------------------
CREATE TABLE Users (
  User_ID       INT AUTO_INCREMENT PRIMARY KEY,
  Username      VARCHAR(50)  NOT NULL,
  Email         VARCHAR(100) NOT NULL,
  Password_Hash VARCHAR(255) NOT NULL,        -- PHP password_hash() output
  FirstName     VARCHAR(50)  NOT NULL,
  LastName      VARCHAR(50)  NOT NULL,
  Role          ENUM('oncologist','researcher','admin') NOT NULL,
  Speciality    VARCHAR(100) NULL,
  Created_Date  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_users_username   UNIQUE (Username),
  CONSTRAINT uq_users_email      UNIQUE (Email)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 3a. Audit_Log
-- ------------------------------------------------------------
CREATE TABLE Audit_Log (
  Log_ID          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  Actor_User_ID   INT          NULL,
  Actor_Username  VARCHAR(50)  NULL,
  Action_Type     VARCHAR(60)  NOT NULL, -- e.g. 'create', 'update', 'delete'
  Entity_Type     VARCHAR(40)  NOT NULL, -- e.g. 'Patient', 'Sample', 'Prediction'
  Entity_ID       VARCHAR(64)  NULL, -- e.g. Patient_ID, Sample_ID, Prediction_ID
  Outcome         ENUM('success','failure','denied') NOT NULL DEFAULT 'success',
  Created_At      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_audit_actor_time (Actor_User_ID, Created_At),
  INDEX idx_audit_entity_time (Entity_Type, Entity_ID, Created_At),
  CONSTRAINT fk_audit_actor FOREIGN KEY (Actor_User_ID)
    REFERENCES Users(User_ID) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 4. Samples
-- ------------------------------------------------------------
CREATE TABLE Samples (
  Sample_ID               INT AUTO_INCREMENT PRIMARY KEY,
  Sample_Code             VARCHAR(30) NULL,       -- Optional external identifier
  Patient_ID              INT         NOT NULL,
  Uploaded_By             INT         NOT NULL,
  Collection_Date         DATE        NOT NULL,
  Sample_Type             VARCHAR(50) NULL,
  Omega_Score             DOUBLE      NOT NULL,   -- model input: Ω score
  Mutation_Gene           VARCHAR(30) NULL,
  Mutation_Type           VARCHAR(50) NULL,
  Protein_Change          VARCHAR(50) NULL,
  Coding_Change           VARCHAR(50) NULL,
  Genomic_Change          VARCHAR(100) NULL,
  Chromosome              VARCHAR(5)  NULL,
  Mutant_Allele_Frequency DOUBLE      NULL,       -- percent (0-100), as in CancerSEEK
  CONSTRAINT uq_samples_code     UNIQUE (Sample_Code),
  CONSTRAINT fk_samples_patient  FOREIGN KEY (Patient_ID)
    REFERENCES Patients(Patient_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_samples_user     FOREIGN KEY (Uploaded_By)
    REFERENCES Users(User_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_samples_maf     CHECK (Mutant_Allele_Frequency IS NULL
                                        OR Mutant_Allele_Frequency BETWEEN 0 AND 100),
  INDEX idx_samples_patient (Patient_ID),
  INDEX idx_samples_mut_gene (Mutation_Gene)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 5. Diagnosis
-- ------------------------------------------------------------
CREATE TABLE Diagnosis (
  Diagnosis_ID     INT AUTO_INCREMENT PRIMARY KEY,
  Patient_ID       INT          NOT NULL,
  Cancer_ID        INT          NOT NULL,
  Diagnosis_Date   DATE         NULL,
  Cancer_Stage     VARCHAR(20)  NULL,          -- AJCC stage; NULL for Normal
  Histopathology   VARCHAR(255) NULL,
  Treatment        VARCHAR(255) NULL,
  Diagnosis_Status ENUM('confirmed','suspected','ruled_out') NOT NULL DEFAULT 'confirmed',
  CONSTRAINT fk_diag_patient FOREIGN KEY (Patient_ID)
    REFERENCES Patients(Patient_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_diag_cancer  FOREIGN KEY (Cancer_ID)
    REFERENCES Cancer_Types(Cancer_ID) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 5a. Diagnosis_Samples (many-to-many link)
-- ------------------------------------------------------------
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

-- ------------------------------------------------------------
-- 6. Biomarkers (39 proteins, seeded in model feature order)
-- ------------------------------------------------------------
CREATE TABLE Biomarkers (
  Biomarker_ID       INT AUTO_INCREMENT PRIMARY KEY,
  Name               VARCHAR(60) NOT NULL,
  Unit               VARCHAR(10) NOT NULL,
  Category           VARCHAR(20) NOT NULL DEFAULT 'protein',
  CONSTRAINT uq_biomarkers_name UNIQUE (Name)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 7. Biomarker_Measurements (link table, 39 rows per sample)
-- ------------------------------------------------------------
CREATE TABLE Biomarker_Measurements (
  Sample_ID    INT    NOT NULL,
  Biomarker_ID INT    NOT NULL,
  Value        DOUBLE NOT NULL,
  PRIMARY KEY (Sample_ID, Biomarker_ID),
  CONSTRAINT fk_bm_sample    FOREIGN KEY (Sample_ID)
    REFERENCES Samples(Sample_ID) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_bm_biomarker FOREIGN KEY (Biomarker_ID)
    REFERENCES Biomarkers(Biomarker_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_bm_value    CHECK (Value >= 0),
  INDEX idx_bm_biomarker (Biomarker_ID)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 8. Predictions
-- ------------------------------------------------------------
CREATE TABLE Predictions (
  Prediction_ID             INT AUTO_INCREMENT PRIMARY KEY,
  Sample_ID                 INT         NOT NULL,
  Date                      DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,  -- timestamp
  Pancancer_Probability     DOUBLE      NOT NULL,
  Prediction_Result         ENUM('cancer','cancer-free') NOT NULL,
  Highest_Protein_Influence DOUBLE      NULL,
  Highest_Biomarker_ID      INT         NULL,
  Model_Version             VARCHAR(30) NOT NULL,
  CONSTRAINT fk_pred_sample    FOREIGN KEY (Sample_ID)
    REFERENCES Samples(Sample_ID) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_pred_biomarker FOREIGN KEY (Highest_Biomarker_ID)
    REFERENCES Biomarkers(Biomarker_ID) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT chk_pred_prob     CHECK (Pancancer_Probability BETWEEN 0 AND 1)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 9. Prediction_Scores (link table, 8 rows per prediction)
-- ------------------------------------------------------------
CREATE TABLE Prediction_Scores (
  Prediction_ID INT    NOT NULL,
  Cancer_ID     INT    NOT NULL,
  Probability   DOUBLE NOT NULL,
  PRIMARY KEY (Prediction_ID, Cancer_ID),
  CONSTRAINT fk_ps_prediction FOREIGN KEY (Prediction_ID)
    REFERENCES Predictions(Prediction_ID) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_ps_cancer FOREIGN KEY (Cancer_ID)
    REFERENCES Cancer_Types(Cancer_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT chk_ps_prob CHECK (Probability BETWEEN 0 AND 1)
) ENGINE=InnoDB;

-- ------------------------------------------------------------
-- 10. Prediction_Feedback
-- ------------------------------------------------------------
CREATE TABLE Prediction_Feedback (
  Feedback_ID         INT AUTO_INCREMENT PRIMARY KEY,
  Prediction_ID       INT  NOT NULL,
  User_ID             INT  NOT NULL,
  Feedback_Type       ENUM('correct','incorrect','unsure') NOT NULL,
  Suggested_Cancer_ID INT  NULL,
  Feedback_Comment    TEXT NULL,
  Created_Date        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT uq_feedback_pred_user UNIQUE (Prediction_ID, User_ID),
  CONSTRAINT fk_fb_prediction FOREIGN KEY (Prediction_ID)
    REFERENCES Predictions(Prediction_ID) ON DELETE CASCADE ON UPDATE CASCADE,
  CONSTRAINT fk_fb_user       FOREIGN KEY (User_ID)
    REFERENCES Users(User_ID) ON DELETE RESTRICT ON UPDATE CASCADE,
  CONSTRAINT fk_fb_cancer     FOREIGN KEY (Suggested_Cancer_ID)
    REFERENCES Cancer_Types(Cancer_ID) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;
