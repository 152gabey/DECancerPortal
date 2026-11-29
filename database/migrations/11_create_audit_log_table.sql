-- Adds the audit event table to an existing database.
USE decancer_portal;

CREATE TABLE Audit_Log (
  Log_ID          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  Actor_User_ID   INT          NULL,
  Actor_Username  VARCHAR(50)  NULL,
  Action_Type     VARCHAR(60)  NOT NULL,
  Entity_Type     VARCHAR(40)  NOT NULL,
  Entity_ID       VARCHAR(64)  NULL,
  Outcome         ENUM('success','failure','denied') NOT NULL DEFAULT 'success',
  Created_At      DATETIME(6)  NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  INDEX idx_audit_actor_time (Actor_User_ID, Created_At),
  INDEX idx_audit_entity_time (Entity_Type, Entity_ID, Created_At),
  CONSTRAINT fk_audit_actor FOREIGN KEY (Actor_User_ID)
    REFERENCES Users(User_ID) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB;
