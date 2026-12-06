-- Manual rollback companion for Migration 041 (MySQL 8.4 compatible)
-- Drops employee_attendance first (FK child), then employee_attendance_request.

DROP TABLE IF EXISTS employee_attendance;
DROP TABLE IF EXISTS employee_attendance_request;
