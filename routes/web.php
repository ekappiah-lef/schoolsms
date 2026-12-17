<?php

Auth::routes();

/* Is the user still signed in? Used by the page to keep an active session alive and before showing a page from history. */
Route::get('/session/ping', function () {
    return response()->json(['signed_in' => \Illuminate\Support\Facades\Auth::check()])->header('Cache-Control', 'no-store');
})->name('session.ping');

/* Health check for deployments and monitoring: the app is up and can reach its database. */
Route::get('/healthz', function () {
    try {
        \Illuminate\Support\Facades\DB::select('select 1');
        return response()->json(['status' => 'ok']);
    } catch (\Throwable $e) {
        return response()->json(['status' => 'database unavailable'], 503);
    }
})->name('healthz');

//Route::get('/test', 'TestController@index')->name('test');
Route::get('/privacy-policy', 'HomeController@privacy_policy')->name('privacy_policy');
Route::get('/terms-of-use', 'HomeController@terms_of_use')->name('terms_of_use');

/* Fees statement linked from admission email/SMS: no login, signed + expiring URL */
Route::get('fees/statement/{student}', 'FeeStatementController@show')->name('fees.statement')->middleware('signed');
/* Report card linked from the parent's SMS: no login, signed + expiring URL */
Route::get('report/{student}/{exam}', 'ReportLinkController@show')->name('reports.link')->middleware(['signed', 'throttle:30,1']);

/* MTN MoMo: parent pays from the statement (signed), status polling (by unguessable reference), MTN callback */
Route::post('pay/momo/{student}', 'MomoController@start')->name('momo.pay')->middleware(['signed', 'throttle:10,1']);
Route::get('pay/momo/status/{reference}', 'MomoController@status')->name('momo.status')->middleware('throttle:60,1');
Route::match(['post', 'put'], 'momo/callback', 'MomoController@callback')->name('momo.callback');
/* Paystack: parent pays from the statement (signed), comes back to the callback; Paystack's webhook (signed with the secret key) */
Route::post('pay/online/{student}', 'PaystackController@start')->name('paystack.pay')->middleware(['signed', 'throttle:10,1']);
Route::get('pay/online/callback', 'PaystackController@callback')->name('paystack.callback')->middleware('throttle:30,1');
Route::post('paystack/webhook', 'PaystackController@webhook')->name('paystack.webhook');
Route::get('pay/online/status/{reference}', 'PaystackController@status')->name('paystack.status')->middleware('throttle:60,1');

/* LEF Control Centre → this school (no login: secret token per school) */
Route::get('control-api/status', 'ControlApiController@status')->middleware('throttle:60,1');
Route::put('control-api/config', 'ControlApiController@config')->middleware('throttle:60,1');
Route::post('control-api/init', 'ControlApiController@init')->middleware('throttle:10,1');
Route::post('control-api/password', 'ControlApiController@password')->middleware('throttle:10,1');
Route::post('control-api/test-message', 'ControlApiController@testMessage')->middleware('throttle:10,1');
Route::get('control-api/roles', 'ControlApiController@roles')->middleware('throttle:60,1');
Route::post('control-api/roles', 'ControlApiController@roles')->middleware('throttle:60,1');
Route::put('control-api/roles/{role}', 'ControlApiController@roles')->middleware('throttle:60,1');
Route::delete('control-api/roles/{role}', 'ControlApiController@roles')->middleware('throttle:60,1');
Route::post('control-api/roles/{role}/members', 'ControlApiController@roles')->middleware('throttle:60,1');
Route::delete('control-api/roles/{role}/members', 'ControlApiController@roles')->middleware('throttle:60,1');

/* Staff clock-in devices (no login: checked by device serial number / token) */
Route::get('iclock/cdata', 'StaffClockController@admsHandshake');
Route::post('iclock/cdata', 'StaffClockController@admsData');
Route::get('iclock/getrequest', 'StaffClockController@admsRequest');
Route::post('iclock/devicecmd', 'StaffClockController@admsRequest');
Route::post('api/staff-clock', 'StaffClockController@punch')->middleware('throttle:120,1');


Route::group(['middleware' => 'auth'], function () {

    /*************** LEF Control Centre (only on the Control Centre site, APP_ROLE=control) *****************/
    if (config('app.role') === 'control') {
        Route::group(['prefix' => 'control', 'namespace' => 'Control'], function () {
            Route::get('/', 'ControlController@index')->name('control.index');
            Route::get('new', 'ControlController@create')->name('control.create');
            Route::post('schools', 'ControlController@store')->name('control.store');
            Route::post('register', 'ControlController@register')->name('control.register');
            Route::get('jobs', 'ControlController@jobsFeed')->name('control.jobs');
            Route::get('schools/{slug}', 'ControlController@show')->name('control.show');
            Route::put('schools/{slug}/config', 'ControlController@config')->name('control.config');
            Route::post('schools/{slug}/keys', 'ControlController@keys')->name('control.keys');
            Route::post('schools/{slug}/action', 'ControlController@action')->name('control.action');
            Route::post('schools/{slug}/messages-mode', 'ControlController@messagesMode')->name('control.messages_mode');
            Route::post('schools/{slug}/test-message', 'ControlController@testMessage')->name('control.test_message');
            Route::post('schools/{slug}/password', 'ControlController@password')->name('control.password');
            Route::post('schools/{slug}/logins-seen', 'ControlController@loginsSeen')->name('control.logins_seen');
            Route::post('schools/{slug}/payouts', 'ControlController@payouts')->name('control.payouts');
            Route::post('schools/{slug}/roles', 'ControlController@roles')->name('control.roles.store');
            Route::put('schools/{slug}/roles/{role}', 'ControlController@roles')->name('control.roles.update');
            Route::delete('schools/{slug}/roles/{role}', 'ControlController@roles')->name('control.roles.destroy');
            Route::post('schools/{slug}/roles/{role}/members', 'ControlController@roles')->name('control.roles.add');
            Route::delete('schools/{slug}/roles/{role}/members', 'ControlController@roles')->name('control.roles.remove');
            Route::post('paystack', 'ControlController@paystackKeys')->name('control.paystack');
        });
    }

    Route::get('/', 'HomeController@dashboard')->name('home');
    Route::get('/home', 'HomeController@dashboard')->name('home');
    Route::get('/dashboard', 'HomeController@dashboard')->name('dashboard');

    /* Switch between the new interface and the classic Blade interface */
    Route::get('/ui/{mode}', 'HomeController@ui_mode')->where('mode', 'new|classic')->name('ui.mode');

    Route::group(['prefix' => 'my_account'], function() {
        Route::get('/', 'MyAccountController@edit_profile')->name('my_account');
        Route::put('/', 'MyAccountController@update_profile')->name('my_account.update');
        Route::put('/change_password', 'MyAccountController@change_pass')->name('my_account.change_pass');
    });

    /*************** Support Team *****************/
    Route::group(['namespace' => 'SupportTeam',], function(){

        /*************** Students *****************/
        Route::group(['prefix' => 'students'], function(){
            Route::put('reset_pass/{st_id}', 'StudentRecordController@reset_pass')->name('st.reset_pass');
            Route::get('graduated', 'StudentRecordController@graduated')->name('students.graduated');
            Route::put('not_graduated/{id}', 'StudentRecordController@not_graduated')->name('st.not_graduated');
            Route::get('list/{class_id}', 'StudentRecordController@listByClass')->name('students.list')->middleware('teamSAT');
            Route::get('search', 'StudentRecordController@search')->name('students.search')->middleware('teamSAT');
            Route::post('notify/{id}', 'StudentRecordController@notify')->name('students.notify')->middleware('teamSA');
            Route::post('status/{student}/deactivate', 'StudentStatusController@deactivate')->name('students.deactivate');
            Route::post('status/{student}/reactivate', 'StudentStatusController@reactivate')->name('students.reactivate');
            Route::post('status/{student}/leave', 'StudentStatusController@leave')->name('students.leave');
            Route::post('status/{student}/readmit', 'StudentStatusController@readmit')->name('students.readmit');

            /* Promotions */
            Route::post('promote_selector', 'PromotionController@selector')->name('students.promote_selector');
            Route::get('promotion/manage', 'PromotionController@manage')->name('students.promotion_manage');
            Route::delete('promotion/reset/{pid}', 'PromotionController@reset')->name('students.promotion_reset');
            Route::delete('promotion/reset_all', 'PromotionController@reset_all')->name('students.promotion_reset_all');
            Route::get('promotion/{fc?}/{fs?}/{tc?}/{ts?}', 'PromotionController@promotion')->name('students.promotion');
            Route::post('promote/{fc}/{fs}/{tc}/{ts}', 'PromotionController@promote')->name('students.promote');

        });

        /*************** Users *****************/
        Route::group(['prefix' => 'users'], function(){
            Route::put('reset_pass/{id}', 'UserController@reset_pass')->name('users.reset_pass');
            Route::post('{user}/signature', 'UserController@signature')->name('users.signature');
            Route::delete('{user}/signature', 'UserController@removeSignature')->name('users.signature.remove');
        });
        Route::get('staff', 'UserController@staff')->name('staff.index');
        Route::get('staff/attendance', 'StaffAttendanceController@index')->name('staff.attendance');
        Route::get('analytics', 'AnalyticsController@index')->name('analytics');
        Route::get('activity-log', 'ActivityLogController@index')->name('activity_log');
        Route::get('departments', 'DepartmentController@index')->name('departments.index');
        Route::post('departments', 'DepartmentController@store')->name('departments.store');
        Route::put('departments/{department}', 'DepartmentController@update')->name('departments.update');
        Route::delete('departments/{department}', 'DepartmentController@destroy')->name('departments.destroy');
        Route::get('lists', 'ListController@index')->name('lists.index');
        Route::put('lists', 'ListController@save')->name('lists.save');
        Route::put('lists/report', 'ListController@saveDesign')->name('lists.design');
        Route::get('roles', 'RoleController@index')->name('roles.index');
        Route::post('roles', 'RoleController@store')->name('roles.store');
        Route::put('roles/{role}', 'RoleController@update')->name('roles.update');
        Route::delete('roles/{role}', 'RoleController@destroy')->name('roles.destroy');
        Route::post('roles/{role}/members', 'RoleController@addMembers')->name('roles.members.add');
        Route::delete('roles/{role}/members', 'RoleController@removeMember')->name('roles.members.remove');
        Route::post('staff/attendance', 'StaffAttendanceController@save')->name('staff.attendance.save');
        Route::get('teachers', function () { return redirect()->route('staff.index', ['tab' => 'teaching']); })->name('teachers.index');

        /*************** TimeTables *****************/
        Route::group(['prefix' => 'timetables'], function(){
            Route::get('/', 'TimeTableController@index')->name('tt.index');

            Route::group(['middleware' => 'timetableEditor'], function() {
                Route::post('/', 'TimeTableController@store')->name('tt.store');
                Route::put('/{tt}', 'TimeTableController@update')->name('tt.update');
                Route::delete('/{tt}', 'TimeTableController@delete')->name('tt.delete');
            });

            /*************** TimeTable Records *****************/
            Route::group(['prefix' => 'records'], function(){

                Route::group(['middleware' => 'timetableEditor'], function(){
                    Route::get('manage/{ttr}', 'TimeTableController@manage')->name('ttr.manage');
                    Route::post('/', 'TimeTableController@store_record')->name('ttr.store');
                    Route::get('edit/{ttr}', 'TimeTableController@edit_record')->name('ttr.edit');
                    Route::put('/{ttr}', 'TimeTableController@update_record')->name('ttr.update');
                });

                Route::get('show/{ttr}', 'TimeTableController@show_record')->name('ttr.show');
                Route::get('print/{ttr}', 'TimeTableController@print_record')->name('ttr.print');
                Route::delete('/{ttr}', 'TimeTableController@delete_record')->name('ttr.destroy')->middleware('super_admin');

            });

            /*************** Time Slots *****************/
            Route::group(['prefix' => 'time_slots', 'middleware' => 'timetableEditor'], function(){
                Route::post('/', 'TimeTableController@store_time_slot')->name('ts.store');
                Route::post('/use/{ttr}', 'TimeTableController@use_time_slot')->name('ts.use');
                Route::get('edit/{ts}', 'TimeTableController@edit_time_slot')->name('ts.edit');
                Route::delete('/{ts}', 'TimeTableController@delete_time_slot')->name('ts.destroy');
                Route::put('/{ts}', 'TimeTableController@update_time_slot')->name('ts.update');
            });

        });

        /*************** Payments *****************/
        Route::group(['prefix' => 'payments'], function(){

            Route::get('manage/{class_id?}', 'PaymentController@manage')->name('payments.manage');
            Route::get('invoice/{id}/{year?}', 'PaymentController@invoice')->name('payments.invoice');
            Route::get('receipts/{id}', 'PaymentController@receipts')->name('payments.receipts');
            Route::get('pdf_receipts/{id}', 'PaymentController@pdf_receipts')->name('payments.pdf_receipts');
            Route::post('select_year', 'PaymentController@select_year')->name('payments.select_year');
            Route::post('select_class', 'PaymentController@select_class')->name('payments.select_class');
            Route::delete('reset_record/{id}', 'PaymentController@reset_record')->name('payments.reset_record');
            Route::delete('cancel/{kind}/{id}', 'PaymentController@cancelBill')->where('kind', 'school|optional')->name('payments.cancel_bill');
            Route::post('write-off/{kind}/{id}', 'PaymentController@writeOff')->where('kind', 'school|optional')->name('payments.write_off');
            Route::post('pay_now/{id}', 'PaymentController@pay_now')->name('payments.pay_now');
            Route::post('invoice/{id}/send', 'PaymentController@sendInvoice')->name('payments.send_invoice');
            Route::post('invoice/{id}/send-report', 'PaymentController@sendReport')->name('payments.send_report');
            Route::post('invoice/{id}/momo', '\App\Http\Controllers\MomoController@staffStart')->name('payments.momo');
            Route::post('invoice/{id}/paystack', '\App\Http\Controllers\PaystackController@staffCharge')->name('payments.paystack');
            Route::post('paystack/otp/{reference}', '\App\Http\Controllers\PaystackController@otp')->name('paystack.otp');
            Route::post('manage/{class_id}/send-invoices', 'PaymentController@sendClassInvoices')->name('payments.send_class_invoices');
            Route::post('send-bills', 'PaymentController@sendAllBills')->name('payments.send_all_bills');
            Route::post('fee-reminders', 'PaymentController@feeReminders')->name('payments.fee_reminders');
            Route::post('next-bills', 'PaymentController@nextBills')->name('payments.next_bills');
            Route::post('copy-term', 'PaymentController@copyTerm')->name('payments.copy_term');
        });

        /*************** Single payment receipts (view / PDF / send to parent) *****************/
        Route::group(['prefix' => 'receipts', 'where' => ['kind' => 'school|optional']], function(){
            Route::get('{kind}/{id}', 'ReceiptController@show')->name('receipts.show');
            Route::get('{kind}/{id}/pdf', 'ReceiptController@pdf')->name('receipts.pdf');
            Route::post('{kind}/{id}/send', 'ReceiptController@send')->name('receipts.send');
        });

        /*************** Finance: dashboard, income & expenses, service rosters *****************/
        Route::get('finance', 'FinanceDashboardController@index')->name('finance.dashboard');
        Route::get('finance/ledger', 'FinanceLedgerController@index')->name('finance.ledger');
        Route::get('finance/trial-balance', 'FinanceLedgerController@trialBalance')->name('finance.trial_balance');
        Route::get('finance/payment-mode', 'FinanceDashboardController@paymentMode')->name('finance.payment_mode');
        Route::get('finance/fee-students', 'FinanceDashboardController@feeStudents')->name('finance.fee_students');
        Route::get('finance/audit-trail', 'FinanceAuditController@index')->name('finance.audit');
        Route::post('finance/audit-trail/{log}/restore', 'FinanceAuditController@restore')->name('finance.audit.restore');
        Route::post('finance/audit-trail/{log}/decide', 'FinanceAuditController@decide')->name('finance.audit.decide');
        Route::get('finance/fee-breakdown', 'FeeBreakdownController@index')->name('finance.fee_breakdown');
        Route::get('finance/sales', 'SalesController@index')->name('finance.sales');
        Route::post('finance/sales/items', 'SalesController@storeItem')->name('finance.sales.items.store');
        Route::put('finance/sales/items/{item}', 'SalesController@updateItem')->name('finance.sales.items.update');
        Route::post('finance/sales/items/{item}/restock', 'SalesController@restock')->name('finance.sales.items.restock');
        Route::post('finance/sales/sell', 'SalesController@sell')->name('finance.sales.sell');
        Route::delete('finance/sales/return/{id}', 'SalesController@returnSale')->name('finance.sales.return');
        Route::get('finance/transactions', 'FinanceTransactionController@index')->name('finance.transactions');
        Route::post('finance/transactions', 'FinanceTransactionController@store')->name('finance.transactions.store');
        Route::get('finance/transactions/{id}/edit', 'FinanceTransactionController@edit')->name('finance.transactions.edit');
        Route::put('finance/transactions/{id}', 'FinanceTransactionController@update')->name('finance.transactions.update');
        Route::delete('finance/transactions/{id}', 'FinanceTransactionController@destroy')->name('finance.transactions.destroy');
        Route::get('finance/transactions/{id}/voucher', 'FinanceTransactionController@voucher')->name('finance.transactions.voucher');
        Route::get('finance/transactions/{id}/voucher/pdf', 'FinanceTransactionController@voucherPdf')->name('finance.transactions.voucher_pdf');
        Route::get('finance/assign', 'AssignServicesController@index')->name('finance.assign');
        Route::post('finance/assign', 'AssignServicesController@save')->name('finance.assign.save');
        Route::get('finance/direct-bills', 'AssignServicesController@directBills')->name('finance.direct_bills');
        Route::post('finance/assign/direct', 'AssignServicesController@direct')->name('finance.assign.direct');
        Route::post('finance/assign/school-fee', 'AssignServicesController@schoolFee')->name('finance.assign.school_fee');
        Route::delete('finance/assign/direct/{charge}', 'AssignServicesController@removeDirect')->name('finance.assign.direct.remove');
        Route::get('finance/services/{group}', 'ServiceRosterController@show')->where('group', 'feeding|bus|extracurricular|sales')->name('finance.services');
        Route::post('finance/services/{group}/add', 'ServiceRosterController@add')->where('group', 'feeding|bus|extracurricular')->name('finance.services.add');

        /*************** Optional fees (feeding, bus, extra-curricular, books) *****************/
        Route::post('optional_fees/pay/{id}', 'OptionalFeeController@pay')->name('optional_fees.pay');
        Route::delete('optional_fees/reset/{id}', 'OptionalFeeController@reset')->name('optional_fees.reset');

        /*************** Finance configuration *****************/
        Route::group(['prefix' => 'finance'], function(){
            Route::get('config', 'FinanceConfigController@index')->name('finance.config');
            Route::post('options', 'FinanceConfigController@storeOption')->name('finance.options.store');
            Route::put('term-days', 'FinanceConfigController@termDays')->name('finance.term_days');
            Route::put('options/{fee_option}', 'FinanceConfigController@updateOption')->name('finance.options.update');
            Route::delete('options/{fee_option}', 'FinanceConfigController@destroyOption')->name('finance.options.destroy');
            Route::post('routes', 'FinanceConfigController@storeRoute')->name('finance.routes.store');
            Route::put('routes/{bus_route}', 'FinanceConfigController@updateRoute')->name('finance.routes.update');
            Route::delete('routes/{bus_route}', 'FinanceConfigController@destroyRoute')->name('finance.routes.destroy');
            Route::post('notices', 'FinanceConfigController@saveNotices')->name('finance.notices');
            Route::post('discounts', 'FinanceConfigController@storeDiscount')->name('finance.discounts.store');
            Route::put('discounts/{fee_discount}', 'FinanceConfigController@updateDiscount')->name('finance.discounts.update');
            Route::delete('discounts/{fee_discount}', 'FinanceConfigController@destroyDiscount')->name('finance.discounts.destroy');
            Route::post('early-payment', 'FinanceConfigController@saveEarlyPayment')->name('finance.early_payment');
        });

        /*************** Pins *****************/
        Route::group(['prefix' => 'pins'], function(){
            Route::get('create', 'PinController@create')->name('pins.create');
            Route::get('/', 'PinController@index')->name('pins.index');
            Route::post('/', 'PinController@store')->name('pins.store');
            Route::get('enter/{id}', 'PinController@enter_pin')->name('pins.enter');
            Route::post('verify/{id}', 'PinController@verify')->name('pins.verify');
            Route::delete('/', 'PinController@destroy')->name('pins.destroy');
        });

        /*************** Marks *****************/
        Route::group(['prefix' => 'marks'], function(){

           // FOR teamSA
            Route::group(['middleware' => 'academicLead'], function(){
                Route::get('tabulation/print/{exam}/{class}/{sec_id}', 'MarkController@print_tabulation')->name('marks.print_tabulation');
            });
            // The academic leads; class teachers and HODs too where the school writes report remarks here (detailed_reports).
            Route::group(['middleware' => 'teamSAT'], function(){
                Route::get('tabulation/{exam?}/{class?}/{sec_id?}', 'MarkController@tabulation')->name('marks.tabulation');
                Route::post('tabulation', 'MarkController@tabulation_select')->name('marks.tabulation_select');
            });

            // FOR teamSAT
            Route::group(['middleware' => 'teamSAT'], function(){
                Route::get('/', 'MarkController@index')->name('marks.index');
                Route::get('manage/{exam}/{class}/{section}/{subject}', 'MarkController@manage')->name('marks.manage');
                Route::put('update/{exam}/{class}/{section}/{subject}', 'MarkController@update')->name('marks.update');
                Route::get('register/{exam}/{class}/{section}/{subject}', 'MarkController@register')->name('marks.register');
                Route::get('history/{exam}/{class}/{section}/{subject}', 'MarkController@history')->name('marks.history');
                Route::post('approval/{exam}/{class}/{section}', 'MarkController@approval')->name('marks.approval');
                Route::get('approvals', 'MarkController@approvals')->name('marks.approvals');
                Route::get('remarks/{exam}/{student}', 'ReportRemarksController@form')->name('marks.remarks.form');
                Route::put('remarks/{exam}/{student}', 'ReportRemarksController@save')->name('marks.remarks.save');
                Route::put('comment_update/{exr_id}', 'MarkController@comment_update')->name('marks.comment_update');
                Route::put('skills_update/{skill}/{exr_id}', 'MarkController@skills_update')->name('marks.skills_update');
                Route::post('selector', 'MarkController@selector')->name('marks.selector');
                Route::get('bulk/{class?}/{section?}', 'MarkController@bulk')->name('marks.bulk');
                Route::post('bulk', 'MarkController@bulk_select')->name('marks.bulk_select');
            });

            Route::get('select_year/{id}', 'MarkController@year_selector')->name('marks.year_selector');
            Route::post('select_year/{id}', 'MarkController@year_selected')->name('marks.year_select');
            Route::get('show/{id}/{year}', 'MarkController@show')->name('marks.show');
            Route::get('print/{id}/{exam_id}/{year}', 'MarkController@print_view')->name('marks.print');
            Route::post('email/{id}/{exam_id}/{year}', 'MarkController@email_report')->name('marks.email_report')->middleware('teamSAT');
            Route::post('sms/{id}/{exam_id}/{year}', 'MarkController@sms_report')->name('marks.sms_report')->middleware('teamSAT');
            Route::post('email-class/{exam}/{class}/{sec_id}', 'MarkController@email_class_reports')->name('marks.email_class_reports')->middleware('teamSAT');

        });

        /*************** Attendance & messages *****************/
        Route::get('attendance', 'AttendanceController@index')->name('attendance.index');
        Route::post('attendance', 'AttendanceController@store')->name('attendance.store');
        Route::post('attendance/alert', 'AttendanceController@alert')->name('attendance.alert');
        Route::get('attendance/report', 'AttendanceReportController@index')->name('attendance.report');
        Route::post('attendance/report/send-all', 'AttendanceReportController@sendAll')->name('attendance.report.send_all');
        Route::get('attendance/report/{student}/pdf', 'AttendanceReportController@pdf')->name('attendance.report.pdf');
        Route::post('attendance/report/{student}/send', 'AttendanceReportController@send')->name('attendance.report.send');
        Route::get('messages', 'MessageController@index')->name('messages.index');
        Route::get('messages/delivery', 'DeliveryReportController@index')->name('messages.delivery');
        Route::get('clearenroll/verify-student', 'ClearEnrollController@student')->name('clearenroll.student');
        Route::get('clearenroll/verify-teacher', 'ClearEnrollController@teacher')->name('clearenroll.teacher');
        Route::post('clearenroll/search', 'ClearEnrollController@search')->name('clearenroll.search');
        Route::get('clearenroll/sync', 'ClearEnrollController@sync')->name('clearenroll.sync');
        Route::post('clearenroll/sync', 'ClearEnrollController@runSync')->name('clearenroll.sync.run');
        Route::get('reports/design', 'ReportDesignController@index')->name('reports.design');
        Route::post('reports/design/{type}', 'ReportDesignController@save')->name('reports.design.save');
        Route::match(['get', 'post'], 'reports/design/{type}/preview', 'ReportDesignController@preview')->name('reports.design.preview');
        Route::get('messages/count', 'MessageController@count')->name('messages.count');
        Route::post('messages', 'MessageController@store')->name('messages.store');
        Route::post('messages/{message}/approve', 'MessageController@approve')->name('messages.approve');
        Route::post('messages/{message}/reject', 'MessageController@reject')->name('messages.reject');

        Route::resource('students', 'StudentRecordController');
        Route::resource('users', 'UserController');
        Route::resource('classes', 'MyClassController');
        Route::get('class-types', 'ClassTypeController@index')->name('class_types.index');
        Route::post('class-types', 'ClassTypeController@store')->name('class_types.store');
        Route::get('school-calendar', 'SchoolCalendarController@index')->name('calendar.index');
        Route::post('school-calendar', 'SchoolCalendarController@save')->name('calendar.save');
        Route::put('class-types/{type}', 'ClassTypeController@update')->name('class_types.update');
        Route::delete('class-types/{type}', 'ClassTypeController@destroy')->name('class_types.destroy');
        Route::get('grade-remarks', 'GradeRemarkController@index')->name('grade_remarks.index');
        Route::post('grade-remarks', 'GradeRemarkController@store')->name('grade_remarks.store');
        Route::put('grade-remarks/{remark}', 'GradeRemarkController@update')->name('grade_remarks.update');
        Route::delete('grade-remarks/{remark}', 'GradeRemarkController@destroy')->name('grade_remarks.destroy');
        Route::resource('sections', 'SectionController');
        Route::resource('subjects', 'SubjectController');
        Route::resource('grades', 'GradeController');
        Route::resource('exams', 'ExamController');
        Route::resource('dorms', 'DormController');
        Route::resource('payments', 'PaymentController');

    });

    /************************ AJAX ****************************/
    Route::group(['prefix' => 'ajax'], function() {
        Route::get('get_lga/{state_id}', 'AjaxController@get_lga')->name('get_lga');
        Route::get('get_class_sections/{class_id}', 'AjaxController@get_class_sections')->name('get_class_sections');
        Route::get('get_class_subjects/{class_id}', 'AjaxController@get_class_subjects')->name('get_class_subjects');
    });

});

/************************ SUPER ADMIN ****************************/
Route::group(['namespace' => 'SuperAdmin','middleware' => 'super_admin', 'prefix' => 'super_admin'], function(){

    Route::get('/settings', 'SettingController@index')->name('settings');
    Route::put('/settings', 'SettingController@update')->name('settings.update');

});

/************************ PARENT ****************************/
Route::group(['namespace' => 'MyParent','middleware' => 'my_parent',], function(){

    Route::get('/my_children', 'MyController@children')->name('my_children');
    Route::get('/statement', 'MyController@statement')->name('my_children.statement');
    Route::get('/statement/pdf', 'MyController@statementPdf')->name('my_children.statement_pdf');

});
