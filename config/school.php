<?php

/*
 | One product, many schools: what is different about this school is switched on here (from its .env),
 | never by changing the code for one school.
 |
 |   SCHOOL_FEATURES   comma-separated switches (see FEATURES below)
 |   SCHOOL_ASSESSMENT the assessment scheme (see 'schemes'); empty = the standard one
 */
return [

    'features' => array_values(array_filter(array_map('trim', explode(',', (string) env('SCHOOL_FEATURES', ''))))),

    /* What each switch does (for reference; App\Support\School::has('…')). */
    'FEATURES' => [
        'subject_positions_only' => 'Results rank students per subject only: no overall position in class.',
        'promotions_academic_admin_only' => 'Only the academic admin (and LEF) promotes students and decides repeats.',
        'discount_to_youngest_sibling' => 'When a student with a discount graduates, the discount moves to their youngest sibling still in school.',
        'report_after_fees_cleared' => 'A report sheet is not sent to parents while the student owes fees (bills still can be).',
        'core_elective_subjects' => 'Subjects are core or elective: report cards, result sheets and mark entry group them.',
        'service_prices_by_level' => 'Services (lunch, breakfast, clubs) can cost differently per class type; a student who starts mid-term pays only the school days left (Settings: school days in the term).',
        'timetables_staff_only' => 'Timetables are for staff only: parents and students do not see them.',
        'report_design_leads_only' => 'Only admins, the academic admin and HODs open the report card design (not class teachers), and the headteacher on the report is chosen from the HODs.',
        'academic_admin_no_fees' => 'The academic admin does not see fees, discounts or billing on a student profile (the finance team only).',
        'reports_on_vacation' => 'Report cards are emailed to parents automatically at 3 pm on the last day of term (held while fees are owed or marks are not approved).',
        'detailed_reports' => 'Report cards use the detailed or benchmarks layout (school header, student details, general remarks, grading explanation; benchmarks for creche and nursery), and class teachers write remarks for the whole class on the Report remarks page.',
        'subjects_off_report' => 'A subject can be kept off the report card (e.g. Well Being): marks are entered, but it is not printed or counted in totals and positions.',
        'departments_by_class_type' => 'Departments cover class types (e.g. Lower Grade, Upper Grade): the head approves the marks of every subject in those classes.',
        'subject_teachers_per_section' => 'A subject can have its own teacher(s) in each section; each enters marks only for their sections.',
        'multiple_class_teachers' => 'A section can have several class teachers (each sees the class, takes the register and writes comments).',
        'accountant_views_students' => 'The accountant sees All students and the student profiles (to find a student and open their payments), but cannot edit them.',
        'auto_send_receipts' => 'A receipt is emailed and sent by SMS to the parent as soon as a payment is recorded.',
        'hod_marks_approval' => 'Class teachers submit the marks of their class and the head of department approves them; approved marks are locked and reports wait for approval.',
        'services_no_carry_over' => 'Services are not carried into the next term: next term is billed only for the services staff add for it.',
        'accountant_exits_students' => 'The accountant can deactivate, reactivate, exit and re-admit students (the three dots on the student profile).',
        'exited_bill_cancel_director' => 'Cancelling a bill of a student who has exited the school goes to the director for approval (Audit trail); the director cancels it straight away.',
        'heads_approve_own_marks' => 'Heads of department and academic heads may also approve marks they entered themselves (as the subject teacher).',
    ],

    'assessment' => env('SCHOOL_ASSESSMENT') ?: 'standard',

    /*
     | Assessment schemes: the score boxes a teacher fills in for a subject, and how they make the total.
     |   parts    every box: key, label, max, group (boxes of a group share a heading and get a group total)
     |   exam     the key of the exam box
     |   weights  null: total = sum of all boxes;  ['class' => 0.5, 'exam' => 0.5]: class boxes (out of 100) and exam (out of 100) weighted
     |   report   labels and values of the report-card columns
     */
    'schemes' => [
        'standard' => [
            'parts' => [
                ['key' => 't1', 'label' => '1st CA', 'max' => 20],
                ['key' => 't2', 'label' => '2nd CA', 'max' => 20],
                ['key' => 'exm', 'label' => 'Exam', 'max' => 60],
            ],
            'exam' => 'exm',
            'weights' => null,
        ],

        // Class score and exam each entered out of 100 (decimals allowed); each counts 50%, the total is the two halves.
        'class_exam_100' => [
            'title' => 'TERMLY STANDARD BASED ASSESSMENT RECORDING REGISTER',
            'parts' => [
                ['key' => 't1', 'label' => 'Class score', 'max' => 100],
                ['key' => 'exm', 'label' => 'Exam score', 'max' => 100],
            ],
            'exam' => 'exm',
            'weights' => ['class' => 0.5, 'exam' => 0.5],
            'report' => ['ca1' => false, 'ca2' => false, 'ca_total' => 'CLASS SCORE (50%)', 'exam' => 'EXAM SCORE (50%)', 'total' => 'TOTAL (100%)'],
        ],

        // Class score and exam each entered out of 50 (already the 50%); the total is their sum.
        'class_exam_50' => [
            'title' => 'TERMLY STANDARD BASED ASSESSMENT RECORDING REGISTER',
            'parts' => [
                ['key' => 't1', 'label' => 'Class score', 'max' => 50],
                ['key' => 'exm', 'label' => 'Exam score', 'max' => 50],
            ],
            'exam' => 'exm',
            'weights' => null,
            'report' => ['ca1' => false, 'ca2' => false, 'ca_total' => 'CLASS SCORE (50%)', 'exam' => 'EXAM SCORE (50%)', 'total' => 'TOTAL (100%)'],
        ],

        // Desvy International School: Termly Standards-Based Assessment Recording Register.
        'desvy_sba' => [
            'title' => 'TERMLY STANDARD BASED ASSESSMENT RECORDING REGISTER',
            'groups' => ['asg' => 'Assignment', 'cex' => 'Class exercise', 'cat' => 'CATs'],
            'parts' => [
                ['key' => 'a1', 'label' => '1', 'max' => 10, 'group' => 'asg'],
                ['key' => 'a2', 'label' => '2', 'max' => 10, 'group' => 'asg'],
                ['key' => 'a3', 'label' => '3', 'max' => 10, 'group' => 'asg'],
                ['key' => 'e1', 'label' => '1', 'max' => 10, 'group' => 'cex'],
                ['key' => 'e2', 'label' => '2', 'max' => 10, 'group' => 'cex'],
                ['key' => 'e3', 'label' => '3', 'max' => 10, 'group' => 'cex'],
                ['key' => 'e4', 'label' => '4', 'max' => 10, 'group' => 'cex'],
                ['key' => 'ct1', 'label' => 'CT1', 'max' => 10, 'group' => 'cat'],
                ['key' => 'ct2', 'label' => 'CT2', 'max' => 10, 'group' => 'cat'],
                ['key' => 'pw', 'label' => 'PW', 'max' => 10, 'group' => 'cat'],
                ['key' => 'exm', 'label' => 'Exam score', 'max' => 100],
            ],
            'exam' => 'exm',
            'weights' => ['class' => 0.5, 'exam' => 0.5],
            'report' => ['ca1' => false, 'ca2' => false, 'ca_total' => 'CLASS SCORE (50%)', 'exam' => 'EXAM SCORE (50%)', 'total' => 'TOTAL (100%)'],
        ],
    ],
];
