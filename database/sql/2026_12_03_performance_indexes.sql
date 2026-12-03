-- Performance indexes for E-Syakl (PostgreSQL 14+).
-- Idempotent: safe to run more than once. CONCURRENTLY = no write lock on the tables,
-- so run this file OUTSIDE a transaction, e.g.:
--   psql -U <user> -d arabic_go -v ON_ERROR_STOP=1 -f 2026_12_03_performance_indexes.sql
-- This file is the only source for these indexes: prod never runs `php artisan migrate`,
-- so there is intentionally no Laravel migration for them.
--
-- Design note: single-column btree indexes on the filtered column. For equal keys PostgreSQL
-- (12+) keeps heap (TID) order, so queries WITHOUT an ORDER BY keep returning rows in the same
-- order as the old sequential scans. Multi-column indexes would return them sorted by the
-- extra columns instead (visible re-ordering in lists). user_log uses two partial indexes for
-- the "latest login / latest activity" lookups.

CREATE INDEX CONCURRENTLY IF NOT EXISTS user_log_activity_idx ON "user_log" (id_user, id_user_log) WHERE status = false;
CREATE INDEX CONCURRENTLY IF NOT EXISTS user_log_login_idx ON "user_log" (id_user, id_user_log) WHERE status = true;
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_student_user_idx ON "class_student" (id_user);
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_student_class_idx ON "class_student" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS syllabus_class_idx ON "syllabus" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS syllabus_student_cs_idx ON "syllabus_student" (id_class_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS syllabus_student_syllabus_idx ON "syllabus_student" (id_syllabus);
CREATE INDEX CONCURRENTLY IF NOT EXISTS quiz_syllabus_idx ON "quiz" (id_syllabus);
CREATE INDEX CONCURRENTLY IF NOT EXISTS quiz_section_quiz_idx ON "quiz_section" (id_quiz);
CREATE INDEX CONCURRENTLY IF NOT EXISTS question_section_idx ON "question" (id_quiz_section);
CREATE INDEX CONCURRENTLY IF NOT EXISTS option_question_idx ON "option" (id_question);
CREATE INDEX CONCURRENTLY IF NOT EXISTS quiz_student_cs_idx ON "quiz_student" (id_class_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS quiz_answer_qs_idx ON "quiz_answer" (id_quiz_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_review_cs_idx ON "class_review" (id_class_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS comment_commented_idx ON "comment" (id_commented);
CREATE INDEX CONCURRENTLY IF NOT EXISTS like_dislike_likeable_idx ON "like_dislike" (id_likeable);
CREATE INDEX CONCURRENTLY IF NOT EXISTS discussion_view_discussion_idx ON "discussion_view" (id_discussion);
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_discussion_class_idx ON "class_discussion" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_lecture_class_idx ON "class_lecture" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS lecture_rating_lecture_idx ON "lecture_rating" (id_lecture);
CREATE INDEX CONCURRENTLY IF NOT EXISTS event_participant_event_idx ON "event_participant" (id_event);
CREATE INDEX CONCURRENTLY IF NOT EXISTS event_participant_participant_idx ON "event_participant" (participant);
CREATE INDEX CONCURRENTLY IF NOT EXISTS project_class_idx ON "project" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS project_student_cs_idx ON "project_student" (id_class_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS project_student_user_idx ON "project_student" (id_user);
CREATE INDEX CONCURRENTLY IF NOT EXISTS project_result_ps_idx ON "project_result" (id_project_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS learning_path_class_class_idx ON "learning_path_class" (id_class);
CREATE INDEX CONCURRENTLY IF NOT EXISTS learning_path_class_lp_idx ON "learning_path_class" (id_learning_path);
CREATE INDEX CONCURRENTLY IF NOT EXISTS point_student_user_idx ON "point_student" (id_user);
CREATE INDEX CONCURRENTLY IF NOT EXISTS class_certificate_cs_idx ON "class_certificate" (id_class_student);
CREATE INDEX CONCURRENTLY IF NOT EXISTS user_purchase_user_idx ON "user_purchase" (id_user);

ANALYZE "user_log", "class_student", "syllabus", "syllabus_student", "quiz", "quiz_section", "question", "option", "quiz_student", "quiz_answer", "class_review", "comment", "like_dislike", "discussion_view", "class_discussion", "class_lecture", "lecture_rating", "event_participant", "project", "project_student", "project_result", "learning_path_class", "point_student", "class_certificate", "user_purchase";

-- Rollback (one statement per index; CONCURRENTLY also needs no transaction):
-- DROP INDEX CONCURRENTLY IF EXISTS user_log_activity_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS user_log_login_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_student_user_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_student_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS syllabus_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS syllabus_student_cs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS syllabus_student_syllabus_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS quiz_syllabus_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS quiz_section_quiz_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS question_section_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS option_question_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS quiz_student_cs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS quiz_answer_qs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_review_cs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS comment_commented_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS like_dislike_likeable_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS discussion_view_discussion_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_discussion_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_lecture_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS lecture_rating_lecture_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS event_participant_event_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS event_participant_participant_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS project_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS project_student_cs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS project_student_user_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS project_result_ps_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS learning_path_class_class_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS learning_path_class_lp_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS point_student_user_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS class_certificate_cs_idx;
-- DROP INDEX CONCURRENTLY IF EXISTS user_purchase_user_idx;
