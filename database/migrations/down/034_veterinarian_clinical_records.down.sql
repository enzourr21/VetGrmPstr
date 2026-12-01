-- Rollback Migration 034: Drop Veterinary Clinic clinical tables in reverse FK order

DROP TABLE IF EXISTS medical_prescription;
DROP TABLE IF EXISTS medical_treatment;
DROP TABLE IF EXISTS medical_diagnostic_test;
DROP TABLE IF EXISTS medical_record_revision;
DROP TABLE IF EXISTS medical_record;
