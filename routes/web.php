<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use App\Http\Controllers\DashboardController;

// Import Controller User
use App\Http\Controllers\User\TryoutController as UserTryoutController;
use App\Http\Controllers\User\CheckoutController;
use App\Http\Controllers\User\WalletController;
use App\Http\Controllers\User\TryoutAkbarController as UserTryoutAkbarController;
use App\Http\Controllers\User\TryoutController; 
use App\Http\Controllers\User\MembershipController;
use App\Http\Controllers\User\AffiliateController as UserAffiliateController;

// Import Controller Admin
use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\UserManagerController;
use App\Http\Controllers\Admin\TryoutManagerController;
use App\Http\Controllers\Admin\QuestionManagerController;
use App\Http\Controllers\Admin\TransactionController;
use App\Http\Controllers\Admin\TryoutAkbarController as AdminTryoutAkbarController;
use App\Http\Controllers\Admin\AffiliateManagerController;
use App\Http\Controllers\Admin\MembershipSettingController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\MembershipPackageController;
use App\Http\Controllers\Admin\AdminAffiliateController;
use App\Http\Controllers\Admin\AdidayaManagerController;
use App\Http\Controllers\Admin\VoucherController; 
use App\Http\Controllers\Admin\TryoutRegistrationController;

// Import Controller API Midtrans
use App\Http\Controllers\Api\MidtransCallbackController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

// Dashboard Umum
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
});

// Profile Routes
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

// ==========================================
// ROLE: USER
// ==========================================
Route::middleware(['auth', 'verified', 'role:user'])->group(function () {
    
    // --- WALLET ---
    Route::get('/wallet', [WalletController::class, 'index'])->name('wallet.index');
    Route::post('/wallet/topup', [WalletController::class, 'topup'])->name('wallet.topup');
    Route::post('/wallet/pay-pending/{transaction}', [WalletController::class, 'payPending'])->name('wallet.payPending');
    Route::post('/wallet/claim-voucher', [WalletController::class, 'claimVoucher'])->name('wallet.claim_voucher');

    // --- PENDAFTARAN TRYOUT ---
    Route::get('/tryout/{tryout}/register', [UserTryoutController::class, 'registerForm'])->name('tryout.register');
    Route::post('/tryout/{tryout}/register', [TryoutController::class, 'processRegistration'])->name('tryout.processRegistration');
    Route::post('/tryout/{tryout}/claim-free', [UserTryoutController::class, 'claimFreeTryout'])->name('tryout.claim-free');
    Route::post('/check-voucher-validity', [TryoutController::class, 'checkVoucher'])->name('voucher.check');

    // --- PENDAFTARAN TRYOUT ---
    Route::get('/tryout/{tryout}/register', [UserTryoutController::class, 'registerForm'])->name('tryout.register');
    Route::post('/tryout/{tryout}/register', [TryoutController::class, 'processRegistration'])->name('tryout.processRegistration');
    Route::post('/check-voucher-validity', [TryoutController::class, 'checkVoucher'])->name('voucher.check');
    
    // === FITUR BARU: UPLOAD PERSYARATAN GRATIS ===
    Route::get('/tryout/{tryout}/upload-syarat', [UserTryoutController::class, 'uploadSyarat'])->name('tryout.upload-syarat');
    Route::post('/tryout/{tryout}/upload-syarat', [UserTryoutController::class, 'storeSyarat'])->name('tryout.store-register');
    Route::get('/tryout/{tryout}/status-syarat', [UserTryoutController::class, 'statusSyarat'])->name('tryout.status-syarat');
    
    // --- TRYOUT ADIDAYA ---
    Route::get('/tryout/adidaya', [TryoutController::class, 'adidaya'])->name('tryout.adidaya');

    // --- TRYOUT KATALOG & DETAIL ---
    Route::get('/tryouts', [UserTryoutController::class, 'index'])->name('tryout.index');
    Route::get('/tryout/{tryout}', [UserTryoutController::class, 'show'])->name('tryout.show');

    // ==========================================
    // --- ROUTE TRYOUT SKB USER ---
    // ==========================================
    Route::get('/tryout-skb', [TryoutController::class, 'indexSkb'])->name('tryout.skb.index');
    Route::get('/tryout-skb/{slug}', [TryoutController::class, 'showSkb'])->name('tryout.skb.show');

    // --- API & MEMBERSHIP ---
    Route::post('/check-email-availability', [UserTryoutController::class, 'checkEmail'])->name('api.check.email');
    Route::get('/membership', [MembershipController::class, 'index'])->name('membership.index');
    Route::post('/membership/buy', [MembershipController::class, 'buy'])->name('membership.buy');

    // --- PEMBAYARAN (CHECKOUT) ---
    Route::get('/checkout/{transaction}', [CheckoutController::class, 'show'])->name('checkout.show');
    Route::post('/checkout/{transaction}/process', [CheckoutController::class, 'process'])->name('checkout.process');
    Route::post('/checkout/callback', [CheckoutController::class, 'callbackInternal'])->name('checkout.callback.internal');

    // --- AFILIASI USER ---
    Route::get('/affiliate', [UserAffiliateController::class, 'index'])->name('affiliate.index');
    Route::post('/affiliate/join', [UserAffiliateController::class, 'join'])->name('affiliate.join');
    Route::post('/affiliate/withdraw', [UserAffiliateController::class, 'withdraw'])->name('affiliate.withdraw');
    Route::post('/affiliate/bank-info', [UserAffiliateController::class, 'updateBankInfo'])->name('affiliate.bank-info');
    Route::post('/affiliate/register', [UserAffiliateController::class, 'register'])->name('affiliate.register');
    Route::put('/affiliate/bank-update', [UserAffiliateController::class, 'updateBankInfo'])->name('affiliate.bank.update');

    // --- TRYOUT SAYA & PROSES UJIAN ---
    Route::get('/my-tryouts', [UserTryoutController::class, 'myTryouts'])->name('tryout.my');
    Route::get('/tryouts/{tryout}/wait', [UserTryoutController::class, 'wait'])->name('tryout.wait');
    Route::get('/tryouts/{tryout}/exam', [UserTryoutController::class, 'exam'])->name('tryout.exam');
    Route::get('/tryouts/{tryout}/exam-bkn', [UserTryoutController::class, 'examBkn'])->name('tryout.exam.bkn');
    Route::post('/tryouts/{tryout}/finish', [UserTryoutController::class, 'finish'])->name('tryout.finish');

    // Menampilkan halaman bundling
    Route::get('/bundling', [TryoutController::class, 'bundlingIndex'])->name('user.bundling.index');
    
    // Memproses checkout bundling
    Route::post('/bundling/checkout', [TryoutController::class, 'processBundlingCheckout'])->name('user.bundling.checkout');

    // --- HASIL, RIWAYAT & RANKING ---
    Route::get('/ranking', [UserTryoutController::class, 'ranking'])->name('ranking.index'); 
    Route::get('/progress', [UserTryoutController::class, 'progress'])->name('tryout.progress');
    Route::post('/tryouts/{tryout}/claim', [UserTryoutController::class, 'claimTryout'])->name('tryout.claim');

    // --- HASIL & RIWAYAT ---
    Route::get('/tryouts/result/{attempt}', [UserTryoutController::class, 'result'])->name('tryout.result');
    Route::get('/tryouts/review/{attempt}', [UserTryoutController::class, 'review'])->name('tryout.review');
    Route::get('/tryouts/{tryout}/leaderboard', [UserTryoutController::class, 'leaderboard'])->name('tryout.leaderboard');
    Route::get('/history', [UserTryoutController::class, 'history'])->name('tryout.history');
    Route::get('/history/{tryout}', [UserTryoutController::class, 'historyDetail'])->name('tryout.history.detail');
    Route::get('/certificate/{attempt}', [UserTryoutController::class, 'certificate'])->name('tryout.certificate');
    Route::post('/tryouts/report-question', [\App\Http\Controllers\User\TryoutController::class, 'reportQuestion'])->name('tryout.report-question');
    Route::post('/tryouts/{tryout}/penalty', [\App\Http\Controllers\User\TryoutController::class, 'incrementPenalty'])->name('tryout.penalty');

    // --- TRYOUT AKBAR ---
    Route::prefix('tryout-akbar')->name('tryout-akbar.')->group(function() {
        Route::get('/', [UserTryoutAkbarController::class, 'index'])->name('index');
        Route::get('/{tryout}', [UserTryoutAkbarController::class, 'show'])->name('show');
        Route::get('/{tryout}/register', [UserTryoutAkbarController::class, 'register'])->name('register');
        Route::post('/{tryout}/register', [UserTryoutAkbarController::class, 'storeRegistration'])->name('store-registration');
        Route::get('/{tryout}/waiting-room', [UserTryoutAkbarController::class, 'waitingRoom'])->name('wait');
    });
});

// ==========================================
// ROLE: ADMIN
// ==========================================
Route::middleware(['auth', 'verified', 'role:admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('dashboard');

    Route::post('/questions/upload-image', [QuestionManagerController::class, 'uploadImage'])
        ->name('questions.upload-image');

    // User Management
    Route::resource('users', UserManagerController::class);
    Route::post('/users/{user}/add-balance', [UserManagerController::class, 'addBalance'])->name('users.add-balance');
    Route::post('/users/{user}/add-membership', [UserManagerController::class, 'addMembership'])->name('users.add-membership');

    Route::post('/tryouts/{tryout}/questions/reorder', [QuestionManagerController::class, 'reorder'])
        ->name('tryouts.questions.reorder');

    Route::delete('/tryouts/{tryout}/questions-bulk', [QuestionManagerController::class, 'bulkDestroy'])
        ->name('tryouts.questions.bulk-destroy');

    // --- Laporan Soal ---
    Route::get('/question-reports', [\App\Http\Controllers\Admin\QuestionReportController::class, 'index'])->name('question-reports.index');
    Route::patch('/question-reports/{report}/status', [\App\Http\Controllers\Admin\QuestionReportController::class, 'updateStatus'])->name('question-reports.update-status');
    Route::delete('/question-reports/{report}', [\App\Http\Controllers\Admin\QuestionReportController::class, 'destroy'])->name('question-reports.destroy');

    // Affiliate Management
    Route::get('/affiliate/withdrawals', [AffiliateManagerController::class, 'withdrawals'])->name('affiliate.withdrawals');
    Route::post('/affiliate/withdrawals/{withdrawal}/approve', [AffiliateManagerController::class, 'approveWithdrawal'])->name('affiliate.approve');
    Route::post('/affiliate/withdrawals/{withdrawal}/reject', [AffiliateManagerController::class, 'rejectWithdrawal'])->name('affiliate.reject');
    Route::get('/affiliate/transactions', [AffiliateManagerController::class, 'transactions'])->name('affiliate.transactions');
    Route::get('/affiliate/leaderboard', [AffiliateManagerController::class, 'leaderboard'])->name('affiliate.leaderboard');
    Route::post('/affiliate/send-reward', [AffiliateManagerController::class, 'sendIndividualReward'])->name('affiliate.send-reward');
    Route::get('/affiliate/export-pdf', [AffiliateManagerController::class, 'exportPdf'])->name('affiliate.export-pdf');
    Route::post('/affiliate/send-bonus', [AffiliateManagerController::class, 'sendSpecialBonus'])->name('admin.affiliate.send-bonus');

    // --- 1. TRYOUT BIASA ---
    Route::resource('tryouts', TryoutManagerController::class);
    Route::get('/tryouts/{tryout}/results', [\App\Http\Controllers\Admin\TryoutManagerController::class, 'results'])->name('tryouts.results');
    Route::delete('/tryouts/attempts/{attempt}', [\App\Http\Controllers\Admin\TryoutManagerController::class, 'destroyAttempt'])->name('tryouts.attempts.destroy');
    Route::post('tryouts/{tryout}/recalculate', [TryoutManagerController::class, 'recalculate'])->name('tryouts.recalculate');

    // ==========================================
    // --- ROUTE ADMIN TRYOUT SKB (DIPERBARUI) --
    // ==========================================
    Route::prefix('tryout-skb')->name('tryout.skb.')->group(function () {
        // 1. Kelola Daftar Formasi (Master)
        Route::get('/', [TryoutManagerController::class, 'indexSkb'])->name('index');
        Route::post('/', [TryoutManagerController::class, 'storeSkbCategory'])->name('store');
        Route::put('/{id}', [TryoutManagerController::class, 'updateSkbCategory'])->name('update');
        Route::delete('/{id}', [TryoutManagerController::class, 'destroySkbCategory'])->name('destroy');

        // 2. Kelola Paket Tryout per Formasi (Detail)
        Route::get('/{slug}/packages', [TryoutManagerController::class, 'manageSkbPackages'])->name('packages');
        Route::post('/{slug}/packages', [TryoutManagerController::class, 'storeSkbPackage'])->name('packages.store');
        Route::put('/packages/{packageId}', [TryoutManagerController::class, 'updateSkbPackage'])->name('packages.update');
        Route::delete('/packages/{packageId}', [TryoutManagerController::class, 'destroySkbPackage'])->name('packages.destroy');
    });
    
    // --- VERIFIKASI SYARAT ---
    Route::get('/tryouts-verifikasi', [TryoutRegistrationController::class, 'index'])->name('tryouts.verifikasi.index');
    Route::post('/tryouts-verifikasi/{registration}', [TryoutRegistrationController::class, 'update'])->name('tryouts.verifikasi.update');

    // --- 2. ADIDAYA MANAGEMENT ---
    Route::resource('adidaya-manage', AdidayaManagerController::class)->names('adidaya');
    Route::get('/adidaya-manage/{tryout}/results', [\App\Http\Controllers\Admin\TryoutManagerController::class, 'results'])->name('adidaya.results');

    // --- 3. TRYOUT AKBAR MANAGEMENT ---
    Route::resource('tryout-akbar', AdminTryoutAkbarController::class);
    Route::get('tryout-akbar/{tryout}/participants', [AdminTryoutAkbarController::class, 'participants'])->name('tryout-akbar.participants');
    Route::post('tryout-akbar/verify/{transaction}', [AdminTryoutAkbarController::class, 'verifyRegistration'])->name('tryout-akbar.verify');
    Route::get('/tryout-akbar/{tryout}/results', [\App\Http\Controllers\Admin\TryoutManagerController::class, 'results'])->name('tryout-akbar.results');

    // Pengaturan Sistem
    Route::get('/settings', [SettingController::class, 'index'])->name('settings.index');
    Route::put('/settings', [SettingController::class, 'update'])->name('settings.update');
    
    // Question Management
    Route::patch('/questions/reorder', [QuestionManagerController::class, 'reorder'])->name('questions.reorder');
    Route::resource('tryouts.questions', QuestionManagerController::class);
    Route::post('/tryouts/{tryout}/questions/import', [QuestionManagerController::class, 'import'])->name('tryouts.questions.import');
    Route::delete('/questions/{question}', [QuestionManagerController::class, 'destroy'])->name('questions.destroy');

    // Transaction Management
    Route::get('/transactions', [TransactionController::class, 'index'])->name('transactions.index');
    Route::post('/transactions/{transaction}/approve', [TransactionController::class, 'approve'])->name('transactions.approve');
    Route::post('/transactions/{transaction}/reject', [TransactionController::class, 'reject'])->name('transactions.reject');

    // --- ROUTE BOT PESERTA FIKTIF ---
    Route::get('/tryouts/{id}/dummies', [TryoutManagerController::class, 'getDummies'])->name('tryouts.dummies.get');
    Route::post('/tryouts/{id}/dummies', [TryoutManagerController::class, 'generateDummies'])->name('tryouts.dummies');
    Route::delete('/tryouts/{id}/dummies', [TryoutManagerController::class, 'clearDummies'])->name('tryouts.dummies.clear');

    // Membership Settings
    Route::get('/membership-setting', [MembershipSettingController::class, 'index'])->name('membership-setting.index');
    Route::post('/membership-setting', [MembershipSettingController::class, 'update'])->name('membership-setting.update');

    // Management Paket Membership
    Route::get('/membership-packages', [MembershipPackageController::class, 'index'])->name('membership-packages.index');
    Route::post('/membership-packages/{id}', [MembershipPackageController::class, 'update'])->name('membership-packages.update');
    Route::post('/membership-packages', [MembershipPackageController::class, 'store'])->name('membership-packages.store');
    Route::delete('/membership-packages/{membershipPackage}', [MembershipPackageController::class, 'destroy'])->name('membership-packages.destroy');

    // Halaman utama kelola afiliasi
    Route::get('/affiliate', [AdminAffiliateController::class, 'index'])->name('affiliate.index');
    Route::post('/affiliate/user/{user}/reward', [AdminAffiliateController::class, 'giveReward'])->name('affiliate.reward');
    Route::post('/affiliate/withdraw/{withdrawal}/status', [AdminAffiliateController::class, 'updateWithdrawStatus'])->name('affiliate.withdraw.status');
    Route::post('/affiliate/settings/competition', [AdminAffiliateController::class, 'updateCompetitionSetting'])->name('affiliate.competition.update');

    // --- VOUCHER SALDO DOMPET ---
    Route::get('/vouchers', [VoucherController::class, 'index'])->name('vouchers.index');
    Route::post('/vouchers', [VoucherController::class, 'store'])->name('vouchers.store');
    Route::delete('/vouchers/{voucher}', [VoucherController::class, 'destroy'])->name('vouchers.destroy');
});

require __DIR__.'/auth.php';