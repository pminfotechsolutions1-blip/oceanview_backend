<?php

use App\Http\Controllers\AdditionalServiceController;
use App\Http\Controllers\CheckoutRequestController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\MaintenanceController;
use App\Http\Controllers\IssueTypeController;
use App\Http\Controllers\CompanyMasterController;
use App\Http\Controllers\BookingIdCodeController;
use App\Http\Controllers\BookingGuestNameOptionController;
use App\Http\Controllers\BookingGuestPhoneOptionController;
use App\Http\Controllers\BookingIdOptionController;
use App\Http\Controllers\BookingTypeController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CreditCompanyController;
use App\Http\Controllers\FoodPlanController;
use App\Http\Controllers\HotelController;
use App\Http\Controllers\InvoiceGenerateController;
use App\Http\Controllers\OtaCommissionStructureController;
use App\Http\Controllers\PaymentModeController;
use App\Http\Controllers\PaymentStatusController;
use App\Http\Controllers\PersonCountController;
use App\Http\Controllers\ReferenceOptionController;
use App\Http\Controllers\RemarkOptionController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\RoomStatusIconController;
use App\Http\Controllers\RoomMasterController;
use App\Http\Controllers\RoomStatusOptionController;
use App\Http\Controllers\RoomTypeController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\ReservationController;
use App\Http\Controllers\AdvanceController;
use App\Http\Controllers\TotalGrossOptionController;
use App\Http\Controllers\HourlyCheckoutBlinkingTimeController;
use App\Http\Controllers\DayAmountTransactionController;
use App\Http\Controllers\VisitingPurposeController;
use App\Http\Controllers\CitizenshipController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CountryController;
use App\Http\Controllers\StateController;
use App\Http\Controllers\DistrictController;
use App\Http\Controllers\CheckInController;
use App\Http\Controllers\CheckInTimeController;
use App\Http\Controllers\GuestAdditionalServiceController;
use App\Http\Controllers\CreditAccountController;
use App\Http\Controllers\AccountNameController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->name('login');
Route::get('/shifts/pending-tally', [\App\Http\Controllers\ShiftController::class, 'pendingTally']);
Route::get('/shifts/check-previous-user', [\App\Http\Controllers\ShiftController::class, 'checkPreviousUser']);
Route::get('/users/check-admin-role', [AuthController::class, 'checkAdminRole']);
Route::get('hotels', [HotelController::class, 'index']);
Route::apiResource('room-status-icons', RoomStatusIconController::class);

use App\Http\Controllers\GuestImageController;

Route::middleware('auth:sanctum')->group(function () {
    // ADMIN ACCESS master: sidebar menus hidden from the admin role (superadmin edits)
    Route::get('admin-access', [\App\Http\Controllers\AdminAccessController::class, 'show']);
    Route::post('admin-access', [\App\Http\Controllers\AdminAccessController::class, 'update']);
    // AC OFF ALERT master + rooms past check-out time
    Route::get('ac-alert', [\App\Http\Controllers\AcAlertController::class, 'show']);
    Route::post('ac-alert', [\App\Http\Controllers\AcAlertController::class, 'update']);
    Route::get('ac-alert/due', [\App\Http\Controllers\AcAlertController::class, 'due']);
    Route::get('guest-images/check-phone', [GuestImageController::class, 'checkPhone']);
    Route::get('check-phone-number', [GuestImageController::class, 'checkPhone']);
    Route::get('guest-images/available-rooms', [GuestImageController::class, 'availableRoomsForUpload']);
    Route::get('available-rooms-for-id-upload', [GuestImageController::class, 'availableRoomsForUpload']);
    Route::post('guest-images/{guest_image}', [GuestImageController::class, 'update']);
    Route::apiResource('guest-images', GuestImageController::class);
    // Dummy (draft) guest submissions: separate from guest-images, moved there on demand
    Route::get('guest-image-drafts', [\App\Http\Controllers\GuestImageDraftController::class, 'index']);
    Route::post('guest-image-drafts', [\App\Http\Controllers\GuestImageDraftController::class, 'store']);
    Route::get('guest-image-drafts/{id}', [\App\Http\Controllers\GuestImageDraftController::class, 'show']);
    Route::post('guest-image-drafts/{id}/move', [\App\Http\Controllers\GuestImageDraftController::class, 'move']);
    Route::post('guest-image-drafts/{id}', [\App\Http\Controllers\GuestImageDraftController::class, 'update']);
    Route::delete('guest-image-drafts/{id}', [\App\Http\Controllers\GuestImageDraftController::class, 'destroy']);
    Route::apiResource('hotels', HotelController::class)->except(['index']);
    Route::apiResource('companies', CompanyController::class);
    Route::apiResource('credit-companies', CreditCompanyController::class);
    Route::apiResource('booking-types', BookingTypeController::class);
    Route::apiResource('room-types', RoomTypeController::class);
    Route::apiResource('food-plans', FoodPlanController::class);
    Route::apiResource('payment-modes', PaymentModeController::class);
    Route::apiResource('person-counts', PersonCountController::class);
    Route::apiResource('invoice-generates', InvoiceGenerateController::class);
    Route::apiResource('payment-statuses', PaymentStatusController::class);
    Route::apiResource('taxes', TaxController::class);
    Route::apiResource('ota-commission-structures', OtaCommissionStructureController::class);
    Route::apiResource('rooms', RoomController::class);
    Route::apiResource('booking-guest-name-options', BookingGuestNameOptionController::class);
    Route::apiResource('booking-id-options', BookingIdOptionController::class);
    Route::apiResource('booking-guest-phone-options', BookingGuestPhoneOptionController::class);
    Route::apiResource('visiting-purposes', VisitingPurposeController::class);
    Route::apiResource('citizenships', CitizenshipController::class);
    Route::apiResource('departments', DepartmentController::class);
    Route::get('/categories/by-department/{departmentId}', [CategoryController::class, 'getByDepartment']);
    Route::apiResource('categories', CategoryController::class);

    // Location Management Routes
    Route::apiResource('countries', CountryController::class);
    Route::get('/states/by-country/{countryId}', [StateController::class, 'getByCountry']);
    Route::apiResource('states', StateController::class);
    Route::get('/districts/by-state/{stateId}', [DistrictController::class, 'getByState']);
    Route::apiResource('districts', DistrictController::class);
    Route::apiResource('reference-options', ReferenceOptionController::class);
    Route::apiResource('remark-options', RemarkOptionController::class);
    Route::apiResource('total-gross-options', TotalGrossOptionController::class);
    Route::apiResource('additional-services', AdditionalServiceController::class);
    Route::apiResource('stock-items', \App\Http\Controllers\StockItemController::class);
    // Attendance: shift timings master (DAY SHIFT / NIGHT SHIFT in / out times)
    Route::apiResource('shift-timings', \App\Http\Controllers\ShiftTimingController::class);
    Route::apiResource('employee-types', \App\Http\Controllers\EmployeeTypeController::class);
    // Masters: AC / NON AC colours (dashboard room box border)
    Route::get('ac-type-colors', [\App\Http\Controllers\AcTypeColorController::class, 'index']);
    Route::post('ac-type-colors', [\App\Http\Controllers\AcTypeColorController::class, 'store']);
    Route::put('ac-type-colors/{id}', [\App\Http\Controllers\AcTypeColorController::class, 'update']);
    Route::delete('ac-type-colors/{id}', [\App\Http\Controllers\AcTypeColorController::class, 'destroy']);
    // Attendance: employees (update is POST so the documents can be sent as multipart)
    Route::get('employees', [\App\Http\Controllers\EmployeeController::class, 'index']);
    Route::post('employees', [\App\Http\Controllers\EmployeeController::class, 'store']);
    Route::get('employees/{employee}', [\App\Http\Controllers\EmployeeController::class, 'show']);
    Route::post('employees/{employee}', [\App\Http\Controllers\EmployeeController::class, 'update']);
    Route::delete('employees/{employee}', [\App\Http\Controllers\EmployeeController::class, 'destroy']);
    Route::post('employees/{employee}/status', [\App\Http\Controllers\EmployeeController::class, 'setStatus']);
    Route::post('employees/{employee}/shift-times', [\App\Http\Controllers\EmployeeController::class, 'saveShiftTimes']);
    // Attendance: IN / OUT photo at reception (any logged-in user) and the present / absent report (admin)
    Route::get('attendance/today', [\App\Http\Controllers\AttendanceController::class, 'today']);
    Route::post('attendance/punch', [\App\Http\Controllers\AttendanceController::class, 'punch']);
    Route::get('attendance/report', [\App\Http\Controllers\AttendanceController::class, 'report']);
    Route::get('attendance/leave-requests', [\App\Http\Controllers\LeaveRequestController::class, 'index']);
    Route::get('attendance/leave-requests/week-off', [\App\Http\Controllers\LeaveRequestController::class, 'weekOff']);
    Route::post('attendance/leave-requests', [\App\Http\Controllers\LeaveRequestController::class, 'store']);
    Route::post('attendance/leave-requests/{id}', [\App\Http\Controllers\LeaveRequestController::class, 'update']);
    Route::post('attendance/leave-requests/{id}/decide', [\App\Http\Controllers\LeaveRequestController::class, 'decide']);
    Route::delete('attendance/leave-requests/{id}', [\App\Http\Controllers\LeaveRequestController::class, 'destroy']);
    Route::get('attendance/monthly', [\App\Http\Controllers\AttendanceController::class, 'monthly']);
    Route::post('attendance/day-mark', [\App\Http\Controllers\AttendanceController::class, 'setDayMark']);
    Route::post('attendance/allow-late', [\App\Http\Controllers\AttendanceController::class, 'allowLate']);
    Route::post('attendance/admin-save',[\App\Http\Controllers\AttendanceController::class, 'adminSave']);
    Route::delete('attendance/{attendance}', [\App\Http\Controllers\AttendanceController::class, 'adminDelete']);
    // Attendance: employee shift roster (which shift on which dates)
    Route::get('employees/{employee}/shift-roster', [\App\Http\Controllers\EmployeeController::class, 'roster']);
    Route::post('employees/{employee}/shift-roster', [\App\Http\Controllers\EmployeeController::class, 'addRoster']);
    Route::delete('employees/{employee}/shift-roster/{roster}', [\App\Http\Controllers\EmployeeController::class, 'deleteRoster']);
    Route::apiResource('stock-ins', \App\Http\Controllers\StockInController::class);
    Route::get('stock-balance', [\App\Http\Controllers\StockSaleController::class, 'balance']);
Route::get('stock-report', [\App\Http\Controllers\StockSaleController::class, 'report']);
    Route::get('stock-sales/water-bottle', [\App\Http\Controllers\StockSaleController::class, 'waterBottle']);
    Route::post('stock-sales/complimentary', [\App\Http\Controllers\StockSaleController::class, 'complimentary']);
    Route::put('stock-sales/{stockSale}/collect', [\App\Http\Controllers\StockSaleController::class, 'collect']);
    Route::put('stock-sales/{stockSale}/pay-mode', [\App\Http\Controllers\StockSaleController::class, 'payMode']);
    Route::apiResource('stock-sales', \App\Http\Controllers\StockSaleController::class)->except(['show']);
    // room items (ALL OUT, IRON BOX ...) lent to a room, returned at checkout
    Route::get('room-items/reminder-due', [\App\Http\Controllers\RoomItemController::class, 'reminderDue']);
    Route::get('room-items', [\App\Http\Controllers\RoomItemController::class, 'items']);
    Route::post('room-items', [\App\Http\Controllers\RoomItemController::class, 'storeItem']);
    Route::put('room-items/{roomItem}', [\App\Http\Controllers\RoomItemController::class, 'updateItem']);
    Route::delete('room-items/{roomItem}', [\App\Http\Controllers\RoomItemController::class, 'destroyItem']);
    Route::get('room-item-issues', [\App\Http\Controllers\RoomItemController::class, 'issues']);
    Route::post('room-item-issues', [\App\Http\Controllers\RoomItemController::class, 'issue']);
    Route::put('room-item-issues/{roomItemIssue}/return', [\App\Http\Controllers\RoomItemController::class, 'returnItem']);
    Route::put('room-item-issues/return-all/{checkInId}', [\App\Http\Controllers\RoomItemController::class, 'returnAll']);
    Route::put('room-item-issues/{roomItemIssue}/pending', [\App\Http\Controllers\RoomItemController::class, 'markPending']);
    Route::put('room-item-issues/pending-all/{checkInId}', [\App\Http\Controllers\RoomItemController::class, 'markPendingAll']);
    Route::delete('room-item-issues/{roomItemIssue}', [\App\Http\Controllers\RoomItemController::class, 'destroyIssue']);
    Route::post('/maintenances/update/{maintenance}', [MaintenanceController::class, 'update']);
    Route::apiResource('maintenances', MaintenanceController::class);
    Route::get('/issue-types/filter', [IssueTypeController::class, 'filter']);
    Route::get('/issue-types/by-dept-and-category/{departmentId}/{categoryId}', [IssueTypeController::class, 'getByDeptAndCategory']);
    Route::apiResource('issue-types', IssueTypeController::class);
    Route::post('/reservations/generate-booking-id', [ReservationController::class, 'generateBookingId']);
    Route::post('/reservations/check-booking-id', [ReservationController::class, 'checkBookingIdUnique']);
    Route::get('/reservations/slot-check', [ReservationController::class, 'slotCheck']); // before apiResource: not {reservation}
    Route::get('/reservations/day-slots', [ReservationController::class, 'daySlots']);
    Route::post('/reservations/{reservation}/cancel', [ReservationController::class, 'cancel']);
    Route::post('/reservations/{reservation}/no-show', [ReservationController::class, 'noShow']);
    Route::post('/reservations/{reservation}/refund', [ReservationController::class, 'refund']);
    // Reservation Refund popup: advance paid / refund voucher
    Route::get('/reservations/{reservation}/refund-info', [ReservationController::class, 'refundInfo']);
    Route::post('/reservations/{reservation}/refund-voucher', [ReservationController::class, 'refundVoucher']);
    Route::apiResource('reservations', ReservationController::class);
    Route::post('/reservations/calculate-gross', [ReservationController::class, 'calculateGross']);
    Route::get('/advances/get-advance-details', [AdvanceController::class, 'getAdvanceDetailsByRoom']);
    Route::get('/advances/summary', [AdvanceController::class, 'summary']);
    Route::apiResource('advances', AdvanceController::class);
    Route::get('/room-masters/calendar', [RoomMasterController::class, 'calendar']);
    Route::get('/room-masters/summary', [RoomMasterController::class, 'summary']);
    Route::get('/room-master/summary', [RoomMasterController::class, 'summary']);
    Route::get('/room-masters/available-rooms', [RoomMasterController::class, 'availableRooms']);
    Route::get('/room-masters/rooms-left', [RoomMasterController::class, 'roomsLeft']);
    Route::get('/room-masters/current-guest', [RoomMasterController::class, 'currentGuest']);
    Route::post('/room-masters/shift', [RoomMasterController::class, 'shiftRoom']);
    Route::post('/room-masters/complete-maintenance', [RoomMasterController::class, 'completeMaintenance']);
    Route::apiResource('room-masters', RoomMasterController::class);
    Route::apiResource('booking-id-codes', BookingIdCodeController::class);
    Route::post('/room-status-options/seed', [RoomStatusOptionController::class, 'seedDefaults']);
    Route::apiResource('room-status-options', RoomStatusOptionController::class);
    Route::get('/company-masters/get-config', [CompanyMasterController::class, 'getConfig']);
    Route::get('/company-masters/by-name/{name}', [CompanyMasterController::class, 'getByName']);
    Route::apiResource('company-masters', CompanyMasterController::class);

    // Hourly Checkout Blinking Time
    Route::apiResource('hourly-checkout-blinking-times', HourlyCheckoutBlinkingTimeController::class);
    Route::get('/day-amount-transactions/summary', [DayAmountTransactionController::class, 'summary']);
    Route::get('/day-amount-transactions/search', [DayAmountTransactionController::class, 'search']);
    Route::apiResource('day-amount-transactions', DayAmountTransactionController::class);
    Route::post('/check-ins/validate-guests', [CheckInController::class, 'validateGuestsCount']);
    Route::get('/check-ins/remaining', [CheckInController::class, 'remainingCheckIns']);
    Route::post('/checkin-time', [CheckInTimeController::class, 'store']);
    Route::get('/checkin-time', [CheckInTimeController::class, 'show']);
    Route::get('/checkin-time/{checkin_id}', [CheckInTimeController::class, 'show']);
    Route::apiResource('check-ins', CheckInController::class);
    Route::get('/occupied-rooms', [CheckInController::class, 'occupiedRooms']);
    Route::post('/check-ins/{checkIn}/shift', [CheckInController::class, 'shiftRoom']);
    Route::post('/check-ins/{checkIn}/mistake-shift', [CheckInController::class, 'mistakeShift']);
    Route::post('/check-ins/{checkIn}/switch-reservation', [CheckInController::class, 'switchReservation']);
    Route::post('/check-ins/{checkIn}/checkout', [CheckInController::class, 'checkout']);
    Route::get('/check-ins/last-checkout/{roomId}', [CheckInController::class, 'getLastCheckoutDetails']);
    Route::post('/check-ins/{checkIn}/rollback-extend', [CheckInController::class, 'rollbackAndExtendStay']);
    Route::post('/calculate-checkin-financials', [CheckInController::class, 'calculate']);

    Route::get('/refund-reports', [\App\Http\Controllers\RefundReportController::class, 'index']);
    Route::post('/refund-reports', [\App\Http\Controllers\RefundReportController::class, 'store']);
    Route::put('/refund-reports/{refundReport}', [\App\Http\Controllers\RefundReportController::class, 'update']);
    Route::delete('/refund-reports/{refundReport}', [\App\Http\Controllers\RefundReportController::class, 'destroy']);

    Route::get('/guest-additional-services/get-guest-details', [GuestAdditionalServiceController::class, 'getGuestDetailsByRoom']);
    Route::get('/guest-additional-services/all-out-rooms', [GuestAdditionalServiceController::class, 'allOutRooms']);
    Route::post('/guest-additional-services/all-out-rooms/{checkInId}/collected', [GuestAdditionalServiceController::class, 'collectAllOut']);
    Route::apiResource('guest-additional-services', GuestAdditionalServiceController::class);

    // Credit Account Routes
    Route::get('/credit-accounts/report', [CreditAccountController::class, 'index']);
    Route::post('/credit-accounts', [CreditAccountController::class, 'store']);
    Route::post('/credit-accounts/{id}/settle', [CreditAccountController::class, 'updateStatus']);

    // Credit Clearance (OTA / company transfers against credit bookings)
    Route::get('/credit-clearances', [\App\Http\Controllers\CreditClearanceController::class, 'index']);
    Route::get('/credit-clearances/search-booking', [\App\Http\Controllers\CreditClearanceController::class, 'searchBooking']);
    Route::get('/credit-clearances/report', [\App\Http\Controllers\CreditClearanceController::class, 'report']);
    Route::get('/credit-clearances/payments-report', [\App\Http\Controllers\CreditClearanceController::class, 'paymentsReport']);
    Route::get('/credit-clearances/companies',[\App\Http\Controllers\CreditClearanceController::class, 'companies']);
    Route::get('/credit-clearances/by-trans-no',[\App\Http\Controllers\CreditClearanceController::class, 'byTransNo']);
    Route::post('/credit-clearances', [\App\Http\Controllers\CreditClearanceController::class, 'store']);
    Route::delete('/credit-clearances/{id}', [\App\Http\Controllers\CreditClearanceController::class, 'destroy']);

    // Room Wise Ledger
    Route::get('/room-wise-ledgers/{id}/history', [\App\Http\Controllers\RoomWiseLedgerController::class, 'getTransactionHistory']);
    Route::post('/room-wise-ledgers/{id}/settle', [\App\Http\Controllers\RoomWiseLedgerController::class, 'settle']);
    Route::match(['get', 'post', 'put'], '/room-wise-ledgers/toggle-credit-by-checkin/{checkInId}', [\App\Http\Controllers\RoomWiseLedgerController::class, 'toggleCreditByCheckIn']);
    Route::match(['get', 'post', 'put'], '/check-ins/{checkInId}/toggle-credit', [\App\Http\Controllers\RoomWiseLedgerController::class, 'toggleCreditByCheckIn']);
    Route::apiResource('room-wise-ledgers', \App\Http\Controllers\RoomWiseLedgerController::class);
    Route::apiResource('account-names', AccountNameController::class);
    Route::get('beverage-upi-account', [\App\Http\Controllers\BeverageUpiAccountController::class, 'index']);
    Route::post('beverage-upi-account', [\App\Http\Controllers\BeverageUpiAccountController::class, 'store']);

    // Sidebar EXPENSES -> EXPENSES DETAILS (update is POST so the bill image can be sent as multipart)
    Route::get('expenses', [\App\Http\Controllers\ExpenseController::class, 'index']);
    Route::get('expenses/balance', [\App\Http\Controllers\ExpenseController::class, 'balance']);
    Route::get('expenses/balances', [\App\Http\Controllers\ExpenseController::class, 'balances']);
    Route::post('expenses', [\App\Http\Controllers\ExpenseController::class, 'store']);
    Route::post('expenses/{id}/update', [\App\Http\Controllers\ExpenseController::class, 'update']);
    Route::delete('expenses/{id}', [\App\Http\Controllers\ExpenseController::class, 'destroy']);

    // Masters -> Expenses: Hotel Names -> Account Names (+ Pay Modes) -> Heads -> Sub Heads
    Route::get('expense-hotels', [\App\Http\Controllers\ExpenseMasterController::class, 'hotels']);
    Route::post('expense-hotels', [\App\Http\Controllers\ExpenseMasterController::class, 'storeHotel']);
    Route::put('expense-hotels/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'updateHotel']);
    Route::delete('expense-hotels/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'destroyHotel']);
    Route::get('expense-pay-modes', [\App\Http\Controllers\ExpenseMasterController::class, 'payModes']);
    Route::post('expense-pay-modes', [\App\Http\Controllers\ExpenseMasterController::class, 'storePayMode']);
    Route::put('expense-pay-modes/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'updatePayMode']);
    Route::delete('expense-pay-modes/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'destroyPayMode']);
    Route::get('expense-accounts', [\App\Http\Controllers\ExpenseMasterController::class, 'accounts']);
    Route::post('expense-accounts', [\App\Http\Controllers\ExpenseMasterController::class, 'storeAccount']);
    Route::put('expense-accounts/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'updateAccount']);
    Route::delete('expense-accounts/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'destroyAccount']);
    Route::get('expense-heads', [\App\Http\Controllers\ExpenseMasterController::class, 'heads']);
    Route::post('expense-heads', [\App\Http\Controllers\ExpenseMasterController::class, 'storeHead']);
    Route::put('expense-heads/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'updateHead']);
    Route::delete('expense-heads/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'destroyHead']);
    Route::get('expense-sub-heads', [\App\Http\Controllers\ExpenseMasterController::class, 'subHeads']);
    Route::post('expense-sub-heads', [\App\Http\Controllers\ExpenseMasterController::class, 'storeSubHead']);
    Route::put('expense-sub-heads/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'updateSubHead']);
    Route::delete('expense-sub-heads/{id}', [\App\Http\Controllers\ExpenseMasterController::class, 'destroySubHead']);

    // Reports
    Route::get('/reports/maintenance-report', [\App\Http\Controllers\ReportController::class, 'maintenanceReport']);
    Route::get('/reports/guest-summary', [\App\Http\Controllers\ReportController::class, 'guestSummary']);
    Route::put('/reports/guest-summary/{id}', [\App\Http\Controllers\ReportController::class, 'update']);
    Route::delete('/reports/guest-summary/{id}', [\App\Http\Controllers\ReportController::class, 'destroy']);
    Route::get('/reports/amount-month-wise-payment', [\App\Http\Controllers\ReportController::class, 'amountMonthWisePaymentReport']);
    Route::get('/reports/amount-date-wise-upi-payment', [\App\Http\Controllers\ReportController::class, 'amountDateWiseUpiPaymentReport']);
    Route::get('/reports/next-invoice-number', [\App\Http\Controllers\ReportController::class, 'getNextInvoiceNumber']);
    Route::get('/reports/reservation-advances', [\App\Http\Controllers\ReportController::class, 'reservationAdvanceReport']);
    Route::get('/reports/invoice-pattern',[\App\Http\Controllers\ReportController::class, 'getInvoicePattern']);
    Route::post('/reports/reset-invoice-sequence',[\App\Http\Controllers\ReportController::class, 'resetInvoiceSequence']);
    Route::post('/reports/delete-invoice/{id}', [\App\Http\Controllers\ReportController::class, 'deleteInvoiceNumber']);
    Route::post('/reports/update-invoice-number/{id}', [\App\Http\Controllers\ReportController::class, 'updateInvoiceNumber']);
    Route::get('/reports/occupancy', [\App\Http\Controllers\ReportController::class, 'occupancyReport']);
    Route::get('/reports/occupancy-data', [\App\Http\Controllers\ReportController::class, 'guestOccupancyData']);
    Route::get('/reports/occupancy-calendar', [\App\Http\Controllers\OccupancyCalendarController::class, 'index']);
    Route::get('/reports/ep-cp-data', [\App\Http\Controllers\ReportController::class, 'epCpReport']);
    Route::get('/reports/complimentary-breakfast', [\App\Http\Controllers\ReportController::class, 'complimentaryBreakfastReport']);
    Route::get('/bulk-rooms', [\App\Http\Controllers\ReportController::class, 'bulkRoomsByBooking']);
    Route::get('/reports/complimentary-breakfast/status',[\App\Http\Controllers\ReportController::class, 'complimentaryBreakfastStatus']);
    Route::post('/reports/complimentary-breakfast/mark',[\App\Http\Controllers\ReportController::class, 'markComplimentaryBreakfast']);
    Route::get('/reports/guest-history', [\App\Http\Controllers\ReportController::class, 'guestHistory']);
    Route::post('/reports/import-guest-history', [\App\Http\Controllers\ReportController::class, 'importGuestHistory']);
    Route::get('/reports/guest-additional-services', [\App\Http\Controllers\ReportController::class, 'guestAdditionalServicesReport']);
    Route::get('reports/guest-movement', [\App\Http\Controllers\GuestMovementReportController::class, 'index']);
    Route::get('reports/pending-actions',[\App\Http\Controllers\ReportController::class, 'pendingActionsReport']);
    Route::post('reports/mark-pending-amount', [\App\Http\Controllers\ReportController::class, 'markPendingAmount']);
    Route::delete('reports/pending-amounts/{id}', [\App\Http\Controllers\ReportController::class, 'clearPendingAmount']);
    // Customer Visits History (top bar guest search, all users)
    Route::get('/guests/search', [\App\Http\Controllers\GuestHistoryController::class, 'search']);
    Route::get('/guests/history', [\App\Http\Controllers\GuestHistoryController::class, 'history']);
    Route::get('/guests/last-details', [\App\Http\Controllers\GuestHistoryController::class, 'lastDetails']);
    Route::post('/guests/history-import', [\App\Http\Controllers\GuestHistoryController::class, 'import']);
    Route::get('/guests/history-import/template', [\App\Http\Controllers\GuestHistoryController::class, 'importTemplate']);
    Route::get('/payment-receipts', [\App\Http\Controllers\PaymentReceiptController::class, 'index']);
    Route::post('/payment-receipts', [\App\Http\Controllers\PaymentReceiptController::class, 'store']);
    Route::put('/payment-receipts/{id}', [\App\Http\Controllers\PaymentReceiptController::class, 'update']);
    Route::delete('/payment-receipts/{id}', [\App\Http\Controllers\PaymentReceiptController::class, 'destroy']);
    Route::get('/guests/history-export', [\App\Http\Controllers\GuestHistoryController::class, 'export']);
    Route::delete('/guests/history-import/{id}', [\App\Http\Controllers\GuestHistoryController::class, 'destroyImport']);
    Route::get('/reports/present-rooms-pending',[\App\Http\Controllers\ReportController::class, 'presentRoomsPendingList']);
    Route::get('/reports/user-report/search',[\App\Http\Controllers\ReportController::class, 'userReportSearch']);
    Route::get('/reports/user-report', [\App\Http\Controllers\ReportController::class, 'userReport']);
    Route::delete('/reports/user-report/delete-entry/{id?}', [\App\Http\Controllers\ReportController::class, 'deleteUserReportEntry']);
    Route::post('/reports/user-report/delete-entry', [\App\Http\Controllers\ReportController::class, 'deleteUserReportEntry']);

    // Old Summary Report APIs
    Route::post('/reports/old-summary-report/upload', [\App\Http\Controllers\ReportController::class, 'uploadOldSummaryReport']);
    Route::post('/reports/upload-old-summary', [\App\Http\Controllers\ReportController::class, 'uploadOldSummaryReport']);
    Route::get('/reports/old-summary-report', [\App\Http\Controllers\ReportController::class, 'oldSummaryReport']);
    Route::get('/reports/month-wise-business-report', [\App\Http\Controllers\ReportController::class, 'monthWiseBusinessReport']);
    Route::get('/reports/arr-report', [\App\Http\Controllers\ReportController::class, 'arrReport']);
    Route::get('/reports/company-wise-business-report',[\App\Http\Controllers\ReportController::class, 'monthWiseBusinessReport']);
    Route::delete('/reports/old-summary-report/{id?}', [\App\Http\Controllers\ReportController::class, 'deleteOldSummaryReportEntry']);

    // Checkout Requests (Dummy Checkout)
    Route::get('/checkout-requests', [CheckoutRequestController::class, 'index']);
    Route::post('/checkout-requests', [CheckoutRequestController::class, 'store']);
    Route::put('/checkout-requests/{id}/complete', [CheckoutRequestController::class, 'complete']);
    Route::delete('/checkout-requests/{id}', [CheckoutRequestController::class, 'destroy']);

    // Shift Management
    Route::post('/shifts/start', [\App\Http\Controllers\ShiftController::class, 'start']);
    Route::post('/shifts/end', [\App\Http\Controllers\ShiftController::class, 'end']);
    Route::get('/shifts/current-totals', [\App\Http\Controllers\ShiftController::class, 'currentTotals']);
    Route::post('/shifts/handover', [\App\Http\Controllers\ShiftController::class, 'handover']);
    Route::get('/shifts/history', [\App\Http\Controllers\ShiftController::class, 'history']);
    Route::get('/shifts/{id}/details', [\App\Http\Controllers\ShiftController::class, 'details']);
    Route::delete('/shifts/records/delete', [\App\Http\Controllers\ShiftController::class, 'deleteShiftRecord']);
    Route::post('/shifts/records/delete', [\App\Http\Controllers\ShiftController::class, 'deleteShiftRecord']);
    Route::put('/shifts/records/update', [\App\Http\Controllers\ShiftController::class, 'updateShiftRecord']);
    Route::post('/shifts/records/update', [\App\Http\Controllers\ShiftController::class, 'updateShiftRecord']);

    // Database Export / Download / Email API
    Route::get('/database/export', [\App\Http\Controllers\DatabaseBackupController::class, 'downloadDump'])->middleware(\App\Http\Middleware\SuperadminOnly::class);
    Route::get('/database/download', [\App\Http\Controllers\DatabaseBackupController::class, 'downloadDump'])->middleware(\App\Http\Middleware\SuperadminOnly::class);
    Route::post('/database/email-backup', [\App\Http\Controllers\DatabaseBackupController::class, 'sendEmailBackup']);
    Route::get('/database/email-backup', [\App\Http\Controllers\DatabaseBackupController::class, 'sendEmailBackup']);
    Route::get('/current-user', function (Request $request) {
        return response()->json([
            'access_token' => $request->bearerToken(),
            'token_type' => 'Bearer',
            'user' => $request->user()
        ]);
    });
    // Login accounts: superadmin only
    Route::middleware(\App\Http\Middleware\SuperadminOnly::class)->group(function () {
        Route::post('/register', [AuthController::class, 'register']);
        Route::get('/users', [AuthController::class, 'index']);
        Route::put('/users/{id}', [AuthController::class, 'update']);
        Route::delete('/users/{id}', [AuthController::class, 'destroy']);
    });
});

Route::post('/public/checkin-time', [CheckInTimeController::class, 'store']);
Route::get('/public/checkin-time', [CheckInTimeController::class, 'show']);
Route::get('/public/checkin-time/{checkin_id}', [CheckInTimeController::class, 'show']);

