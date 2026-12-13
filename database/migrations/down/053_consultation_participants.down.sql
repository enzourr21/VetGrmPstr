-- Rollback for Migration 053: Consultation Participants
SET time_zone = '+00:00';

DROP TABLE IF EXISTS consultation_participants;
