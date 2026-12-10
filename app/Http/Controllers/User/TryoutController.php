<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\Tryout;
use App\Models\Question;
use App\Models\ExamAttempt;
use App\Models\Transaction;
use App\Models\WalletTransaction;
use App\Models\TryoutRegistration; 
use App\Models\User; 
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Models\SkbCategory;

class TryoutController extends Controller
{
    /**
     * Batas durasi maksimal tryout dalam detik (maksimal 100 menit = 6000 detik)
     */
    private function getMaxDurationSeconds(Tryout $tryout): int
    {
        $rawMinutes = (int) ($tryout->duration ?? $tryout->duration_minutes ?? 100);
        $cappedMinutes = $rawMinutes > 0 ? min($rawMinutes, 100) : 100;

        return $cappedMinutes * 60;
    }

    /**
     * Helper terpusat untuk menyelesaikan sesi ujian & menghitung skor dengan batas waktu maksimal 100 menit
     */
    private function finalizeAttempt(ExamAttempt $attempt, Tryout $tryout, ?array $submittedAnswers = null, ?Carbon $requestedEnd = null): ExamAttempt
    {
        $maxSeconds = $this->getMaxDurationSeconds($tryout);
        $startTime = Carbon::parse($attempt->created_at);
        $maxEndTime = $startTime->copy()->addSeconds($maxSeconds);

        $targetEnd = $requestedEnd ?? now();
        if ($targetEnd->lessThan($startTime)) {
            $targetEnd = $startTime->copy()->addSecond();
        }
        $completedAt = $targetEnd->greaterThan($maxEndTime) ? $maxEndTime : $targetEnd;

        $answers = $submittedAnswers;
        if ($answers === null) {
            $answers = is_string($attempt->answers)
                ? (json_decode($attempt->answers, true) ?? [])
                : ($attempt->answers ?? []);
        }

        $questions = $tryout->relationLoaded('questions')
            ? $tryout->questions
            : $tryout->questions()->get();

        if ($tryout->category === 'skb') {
            $skbScore = 0;
            foreach ($questions as $q) {
                $ans = $answers[$q->id] ?? null;
                if ($ans !== null && strtoupper(trim((string) $ans)) === strtoupper(trim((string) $q->correct_answer))) {
                    $skbScore += 5;
                }
            }

            $pgSkb = $tryout->passing_grade ?? 0;
            $isPassed = $skbScore >= $pgSkb;

            $attempt->update([
                'answers' => $answers,
                'twk_score' => 0,
                'tiu_score' => 0,
                'tkp_score' => 0,
                'total_score' => $skbScore,
                'is_passed' => $isPassed,
                'completed_at' => $completedAt,
            ]);
        } else {
            $twk = 0;
            $tiu = 0;
            $tkp = 0;

            foreach ($questions as $q) {
                $ans = $answers[$q->id] ?? null;
                if ($q->type === 'TKP') {
                    $tkpScoreMap = is_string($q->tkp_scores) ? json_decode($q->tkp_scores, true) : $q->tkp_scores;
                    $tkp += (int) ($tkpScoreMap[$ans] ?? 0);
                } else {
                    if ($ans !== null && strtoupper(trim((string) $ans)) === strtoupper(trim((string) $q->correct_answer))) {
                        if ($q->type === 'TWK') $twk += 5;
                        if ($q->type === 'TIU') $tiu += 5;
                    }
                }
            }

            $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65;
            $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80;
            $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;
            $isPassed = ($twk >= $pgTwk && $tiu >= $pgTiu && $tkp >= $pgTkp);

            $attempt->update([
                'answers' => $answers,
                'twk_score' => $twk,
                'tiu_score' => $tiu,
                'tkp_score' => $tkp,
                'total_score' => $twk + $tiu + $tkp,
                'is_passed' => $isPassed,
                'completed_at' => $completedAt,
            ]);
        }

        return $attempt->fresh();
    }

    /**
     * Helper untuk mengecek apakah user memiliki Akses Premium (Sudah Bayar / VIP / Tryout Tipe Gratis)
     */
    private function hasPremiumAccess(Tryout $tryout)
    {
        if ($tryout->type === 'free' || !$tryout->is_paid) {
            return true;
        }

        $user = auth()->user();
        
        if ($user->membership_expires_at && now()->lt($user->membership_expires_at)) {
            return true;
        }

        return Transaction::where('tryout_id', $tryout->id)
            ->whereIn('status', ['paid', 'success'])
            ->where(function($query) use ($user) {
                $query->where('user_id', $user->id)
                      ->orWhereJsonContains('participants_data', $user->email);
            })
            ->exists();
    }

    /**
     * Klaim langsung paket Tryout Gratis (Full Akses) agar masuk ke tab Milik Saya
     */
    public function claimFreeTryout(Tryout $tryout)
    {
        if ($tryout->type !== 'free' && $tryout->is_paid) {
            return back()->with('error', 'Paket ini memerlukan verifikasi atau pembayaran.');
        }

        $now = now();
        if ($tryout->registration_start_at && $now->lt($tryout->registration_start_at)) {
            return back()->with('error', 'Pendaftaran untuk tryout ini belum dibuka.');
        }
        if ($tryout->registration_end_at && $now->gt($tryout->registration_end_at)) {
            return back()->with('error', 'Pendaftaran untuk tryout ini telah ditutup.');
        }

        $user = auth()->user();

        $alreadyOwned = Transaction::where('tryout_id', $tryout->id)
            ->whereIn('status', ['paid', 'success'])
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                  ->orWhereJsonContains('participants_data', $user->email);
            })
            ->exists();

        if (!$alreadyOwned) {
            Transaction::create([
                'user_id'           => $user->id,
                'tryout_id'         => $tryout->id,
                'invoice_code'      => 'FREE-' . strtoupper(Str::random(10)),
                'unit_price'        => 0,
                'qty'               => 1,
                'amount'            => 0,
                'participants_data' => [$user->email],
                'status'            => 'paid',
                'metadata'          => [
                    'note' => 'Klaim paket tryout gratis (full akses)'
                ]
            ]);
        }

        $redirectRoute = $tryout->category === 'skb' ? 'tryout.skb.index' : 'tryout.index';
        return redirect()->route($redirectRoute, ['tab' => 'my_tryouts'])
            ->with('tryout_popup', 'Silahkan akses tryout pada tab Milik Saya.');
    }

    /**
     * Fitur khusus Member Adidaya (Premium) untuk mengklaim TO ke Milik Saya secara gratis
     */
    public function claimTryout(Tryout $tryout)
    {
        $user = auth()->user();
        
        if (!$user->membership_expires_at || now()->greaterThan($user->membership_expires_at)) {
            return back()->with('error', 'Fitur klaim ini hanya untuk member Adidaya aktif.');
        }

        $exists = Transaction::where('user_id', $user->id)->where('tryout_id', $tryout->id)->where('status', 'paid')->exists();
        if ($exists) {
            return back()->with('tryout_popup', 'Silahkan akses tryout pada tab Milik Saya.');
        }

        Transaction::create([
            'user_id' => $user->id,
            'tryout_id' => $tryout->id,
            'invoice_code' => 'CLAIM-' . strtoupper(Str::random(10)),
            'unit_price' => 0,
            'qty' => 1,
            'amount' => 0,
            'participants_data' => [$user->email],
            'status' => 'paid',
            'metadata' => [
                'note' => 'Klaim otomatis member Adidaya'
            ]
        ]);

        return back()->with('tryout_popup', 'Silahkan akses tryout pada tab Milik Saya.');
    }

    /**
     * Helper Query Katalog & Tryout Saya berdasarkan Kategori ('skd' atau 'skb')
     */
    private function getTryoutCatalogAndOwned(Request $request, string $category = 'skd')
    {
        $user = auth()->user();
        $userId = $user->id; 
        $userEmail = $user->email; 
        $isPremiumMember = $user->membership_expires_at && now()->lt($user->membership_expires_at);

        $categoryFilter = function($query) use ($category) {
            if ($category === 'skb') {
                $query->where('category', 'skb');
            } else {
                $query->where(function($q) {
                    $q->where('category', 'skd')->orWhereNull('category');
                });
            }
        };

        $ownedTryoutIdsQuery = function($q) use ($user, $userId, $userEmail) {
            $q->whereHas('transactions', function($tQ) use ($user, $userEmail) {
                $tQ->whereIn('status', ['paid', 'success'])
                  ->where(function($sq) use ($user, $userEmail) {
                      $sq->where('user_id', $user->id)
                         ->orWhereJsonContains('participants_data', $userEmail);
                  });
            })
            ->orWhereHas('examAttempts', function($eQ) use ($userId) {
                $eQ->where('user_id', $userId);
            })
            ->orWhereIn('id', function($sub) use ($userId) {
                $sub->select('tryout_id')
                    ->from('tryout_registrations')
                    ->where('user_id', $userId)
                    ->where('status', 'approved');
            });
        };

        $catalogTryouts = Tryout::query()
            ->with('skbCategory')
            ->where('is_published', true)
            ->where($categoryFilter)
            ->when($request->filled('skb_category'), function ($q) use ($request) {
                $q->whereHas('skbCategory', fn($sq) => $sq->where('slug', $request->skb_category));
            })
            ->where(function ($query) {
                $query->whereNotIn('type', ['akbar', 'adidaya'])->orWhereNull('type');
            })
            ->where(function($q) use ($ownedTryoutIdsQuery) {
                $q->whereNot(function($subQ) use ($ownedTryoutIdsQuery) {
                    $ownedTryoutIdsQuery($subQ);
                });
            })
            ->withCount('questions')
            ->when($request->search, fn($q, $s) => $q->where('title', 'like', "%{$s}%"))
            ->latest()
            ->get();

        $myTryouts = Tryout::query()
            ->with('skbCategory')
            ->where('is_published', true)
            ->where($categoryFilter)
            ->when($request->filled('skb_category'), function ($q) use ($request) {
                $q->whereHas('skbCategory', fn($sq) => $sq->where('slug', $request->skb_category));
            })
            ->where(function ($query) {
                $query->whereNotIn('type', ['akbar', 'adidaya'])->orWhereNull('type');
            })
            ->where(function($q) use ($ownedTryoutIdsQuery) {
                $ownedTryoutIdsQuery($q);
            })
            ->withCount('questions')
            ->withCount(['examAttempts as attempts_count' => function($q) use ($userId) {
                $q->where('user_id', $userId);
            }])
            ->when($request->search, fn($q, $s) => $q->where('title', 'like', "%{$s}%"))
            ->latest()
            ->get();

        $myTryouts->transform(function ($tryout) use ($userId, $userEmail, $isPremiumMember) {
            $hasPremium = false;
            if ($isPremiumMember || $tryout->type === 'free' || !$tryout->is_paid) {
                $hasPremium = true;
            } else {
                $hasPremium = \App\Models\Transaction::where('tryout_id', $tryout->id)
                    ->whereIn('status', ['paid', 'success'])
                    ->where(function($sq) use ($userId, $userEmail) {
                        $sq->where('user_id', $userId)
                           ->orWhereJsonContains('participants_data', $userEmail);
                    })
                    ->exists();
            }

            $maxAttempts = $hasPremium ? 3 : 1;
            if ($tryout->type === 'akbar') $maxAttempts = 1;

            $tryout->user_access_type = ($tryout->type === 'free' || !$tryout->is_paid) ? 'Gratis (Full Akses)' : ($hasPremium ? 'Premium' : 'Gratis');
            $tryout->max_attempts = $maxAttempts;
            $tryout->remaining_attempts = max(0, $maxAttempts - $tryout->attempts_count);

            return $tryout;
        });

        return [
            'catalogTryouts' => $catalogTryouts,
            'myTryouts' => $myTryouts,
            'filters' => $request->only(['search']),
            'isPremiumMember' => $isPremiumMember,
            'category' => $category
        ];
    }

    public function index(Request $request)
    {
        $data = $this->getTryoutCatalogAndOwned($request, 'skd');
        return Inertia::render('User/Tryout/Index', $data);
    }

    public function indexSkb(Request $request)
    {
        $data = $this->getTryoutCatalogAndOwned($request, 'skb');

        $data['categories'] = SkbCategory::where('is_active', true)
            ->withCount(['tryouts' => function ($q) {
                $q->where('category', 'skb')
                  ->where('is_published', true);
            }])
            ->latest()
            ->get();

        $data['filters']['skb_category'] = $request->skb_category;

        return Inertia::render('User/Tryout/IndexSkb', $data);
    }

    public function show(Tryout $tryout)
    {
        $now = now();
        $isClosed = ($tryout->registration_end_at && $now->greaterThan($tryout->registration_end_at)) || 
                    ($tryout->end_date && $now->greaterThan($tryout->end_date));

        $user = auth()->user();

        $registration = \App\Models\TryoutRegistration::where('user_id', $user->id)
            ->where('tryout_id', $tryout->id)
            ->latest()
            ->first();

        $isFree = ($tryout->type === 'free' || !$tryout->is_paid);
        $isPaidOnly = ($tryout->type === 'paid');

        $hasPaid = $user
            ? Transaction::where('tryout_id', $tryout->id)
                ->whereIn('status', ['paid', 'success'])
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)
                      ->orWhereJsonContains('participants_data', $user->email);
                })
                ->exists()
            : false;

        if ($isFree) {
            $packages = [
                [
                    'id'          => 'gratis',
                    'name'        => 'Gratis (Full Akses)',
                    'price'       => 0,
                    'description' => 'Akses 3x pengerjaan, pembahasan lengkap, ranking, & sertifikat.',
                    'is_premium'  => false,
                ],
            ];
        } elseif ($isPaidOnly) {
            $packages = [
                [
                    'id'          => 'premium',
                    'name'        => 'Akses Premium',
                    'price'       => $tryout->price > 0 ? $tryout->price : 50000,
                    'description' => 'Akses 3x pengerjaan, pembahasan, ranking, & sertifikat.',
                    'is_premium'  => true,
                ],
            ];
        } else {
            $packages = [
                [
                    'id'          => 'gratis',
                    'name'        => 'Gratis',
                    'price'       => 0,
                    'description' => 'Akses 1x pengerjaan tanpa pembahasan lengkap.',
                    'is_premium'  => false,
                ],
                [
                    'id'          => 'premium',
                    'name'        => 'Premium',
                    'price'       => $tryout->price > 0 ? $tryout->price : 50000,
                    'description' => 'Akses 3x pengerjaan, pembahasan, ranking, & sertifikat.',
                    'is_premium'  => true,
                ],
            ];
        }

        return Inertia::render('User/Tryout/Show', [
            'tryout'                 => $tryout->loadCount('questions'),
            'is_registration_closed' => $isClosed,
            'packages'               => $packages,
            'registrationStatus'     => $registration ? $registration->status : null, 
            'hasPaid'                => $hasPaid,
        ]);
    }

    public function uploadSyarat(Tryout $tryout)
    {
        if ($tryout->type === 'free' || !$tryout->is_paid) {
            return $this->claimFreeTryout($tryout);
        }

        $now = now();

        if ($tryout->registration_start_at && $now->lt($tryout->registration_start_at)) {
            return redirect()->route('tryout.show', $tryout->id)->with('error', 'Pendaftaran untuk tryout ini belum dibuka.');
        }

        if ($tryout->registration_end_at && $now->gt($tryout->registration_end_at)) {
            return redirect()->route('tryout.show', $tryout->id)->with('error', 'Pendaftaran untuk tryout ini telah ditutup.');
        }

        return Inertia::render('User/Tryout/UploadSyarat', [
            'tryout' => $tryout
        ]);
    }

    public function storeSyarat(Request $request, Tryout $tryout)
    {
        $request->validate([
            'proof_follow' => 'required|image|mimes:jpg,jpeg,png|max:1024',
            'proof_comment' => 'required|image|mimes:jpg,jpeg,png|max:1024',
        ], [
            'proof_follow.required' => 'Bukti follow Instagram wajib diunggah.',
            'proof_follow.image' => 'Bukti follow harus berupa file gambar.',
            'proof_follow.max' => 'Ukuran gambar bukti follow maksimal 1MB.',
            'proof_comment.required' => 'Bukti komentar & tag teman wajib diunggah.',
            'proof_comment.image' => 'Bukti komentar harus berupa file gambar.',
            'proof_comment.max' => 'Ukuran gambar bukti komentar maksimal 1MB.',
        ]);

        $followPath = $request->file('proof_follow')->store('proofs', 'public');
        $commentPath = $request->file('proof_comment')->store('proofs', 'public');

        TryoutRegistration::create([
            'user_id' => auth()->id(),
            'tryout_id' => $tryout->id,
            'proof_follow' => $followPath,
            'proof_comment' => $commentPath,
            'status' => 'pending', 
        ]);

        return redirect()->route('tryout.status-syarat', $tryout->id);
    }

    public function statusSyarat(Tryout $tryout)
    {
        $registration = TryoutRegistration::where('user_id', auth()->id())
            ->where('tryout_id', $tryout->id)
            ->firstOrFail();

        return Inertia::render('User/Tryout/StatusSyarat', [
            'tryout' => $tryout->only(['id', 'title', 'category']),
            'status' => $registration->status,
        ]);
    }

    public function processRegistration(Request $request, Tryout $tryout)
    {
        if (!$tryout->is_paid || $tryout->price <= 0) {
            return back()->withErrors(['message' => 'Paket ini sepenuhnya gratis, tidak perlu melakukan pembelian.']);
        }

        $now = now();
        if ($tryout->registration_start_at && $now->lt($tryout->registration_start_at)) {
            return back()->withErrors(['message' => 'Pendaftaran untuk tryout ini belum dibuka.']);
        }
        if ($tryout->registration_end_at && $now->gt($tryout->registration_end_at)) {
            return back()->withErrors(['message' => 'Pendaftaran untuk tryout ini telah ditutup.']);
        }
        if ($tryout->end_date && $now->greaterThan($tryout->end_date)) {
            return back()->withErrors(['message' => 'Masa pengerjaan tryout ini sudah berakhir.']);
        }

        $request->validate([
            'payment_method' => 'required|in:wallet,midtrans',
            'emails' => 'array|max:5',
            'emails.*' => 'required|email|exists:users,email|distinct',
            'voucher_code' => 'nullable|string', 
        ]);

        $participants = collect([auth()->user()->email])->merge($request->emails ?? [])->unique()->values();
        $qty = $participants->count();

        $discount = 0;
        if ($qty == 2) $discount = 0.10;
        elseif ($qty == 3) $discount = 0.15;
        elseif ($qty == 4) $discount = 0.20;
        elseif ($qty >= 5) $discount = 0.25;

        $referrerId = null;
        $discountVoucher = 0;
        $commission = 0;

        if ($request->filled('voucher_code')) {
            $referrer = User::where('affiliate_code', trim($request->voucher_code))->first();
            if ($referrer) {
                if ($referrer->id !== auth()->id()) {
                    $referrerId = $referrer->id;
                    $discountVoucher = 2000; 
                    $commission = 2000;      
                } else {
                    return back()->withErrors(['voucher_code' => 'Anda tidak dapat menggunakan kode afiliasi Anda sendiri.']);
                }
            } else {
                return back()->withErrors(['voucher_code' => 'Kode voucher atau token afiliasi tidak valid.']);
            }
        }

        $totalHargaAwal = $tryout->price * $qty;
        $finalAmount = ($totalHargaAwal - ($totalHargaAwal * $discount)) - $discountVoucher;
        $finalAmount = max(0, $finalAmount); 
        $invoice = 'INV-' . strtoupper(Str::random(10));

        if ($request->payment_method === 'wallet') {
            $user = auth()->user();
            if ($user->balance < $finalAmount) {
                return back()->withErrors(['payment' => 'Saldo dompet tidak mencukupi.']);
            }

            DB::transaction(function () use ($user, $tryout, $finalAmount, $participants, $qty, $invoice, $referrerId, $commission, $discountVoucher) {
                $user->decrement('balance', $finalAmount);
                
                WalletTransaction::create([
                    'user_id' => $user->id, 
                    'type' => 'debit', 
                    'amount' => $finalAmount, 
                    'description' => 'Bayar Tryout: ' . $tryout->title, 
                    'status' => 'success', 
                    'proof_payment' => 'WALLET-SYSTEM'
                ]);
                
                Transaction::create([
                    'user_id' => $user->id, 
                    'tryout_id' => $tryout->id, 
                    'referrer_id' => $referrerId,
                    'invoice_code' => $invoice, 
                    'unit_price' => $tryout->price, 
                    'qty' => $qty, 
                    'amount' => $finalAmount, 
                    'discount_amount' => $discountVoucher,
                    'affiliate_commission' => $commission,
                    'participants_data' => $participants->all(), 
                    'status' => 'paid',
                    'metadata' => [
                        'base_price' => $tryout->price,
                        'jumlah_orang' => $qty,
                        'token_afiliasi' => $referrerId ? trim(request('voucher_code')) : null
                    ]
                ]);

                if ($referrerId) {
                    User::find($referrerId)->increment('affiliate_balance', $commission);
                }
            });

            $redirectRoute = $tryout->category === 'skb' ? 'tryout.skb.index' : 'tryout.index';
            return redirect()->route($redirectRoute, ['tab' => 'my_tryouts'])
                ->with('tryout_popup', 'Silahkan akses tryout pada tab Milik Saya.');
        }

        $transaction = Transaction::create([
            'user_id' => auth()->id(), 
            'tryout_id' => $tryout->id, 
            'referrer_id' => $referrerId,
            'invoice_code' => $invoice, 
            'unit_price' => $tryout->price, 
            'qty' => $qty, 
            'amount' => $finalAmount, 
            'discount_amount' => $discountVoucher,
            'affiliate_commission' => $commission,
            'participants_data' => $participants->all(), 
            'status' => 'pending',
            'metadata' => [
                'base_price' => $tryout->price,
                'jumlah_orang' => $qty,
                'token_afiliasi' => $referrerId ? trim($request->voucher_code) : null
            ]
        ]);
        
        return redirect()->route('checkout.show', $transaction->id);
    }

    public function adidaya()
    {
        $tryouts = Tryout::where('type', 'adidaya')
            ->where('is_published', true)
            ->latest()
            ->get();

        return Inertia::render('User/Tryout/AdidayaIndex', [
            'tryouts' => $tryouts
        ]);
    }

    public function myTryouts(Request $request)
    {
        $user = auth()->user();
        $userEmail = $user->email;
        $userId = $user->id;
        $isPremiumMember = $user->membership_expires_at && now()->lt($user->membership_expires_at);

        $tryouts = Tryout::query()
            ->where('is_published', true)
            ->where(function ($query) {
                $query->whereNotIn('type', ['akbar', 'adidaya'])
                      ->orWhereNull('type');
            })
            ->where(function($query) use ($userId, $userEmail, $isPremiumMember) {
                $query->whereHas('transactions', function($q) use ($userId, $userEmail) {
                    $q->whereIn('status', ['paid', 'success'])
                      ->where(function($sq) use ($userId, $userEmail) {
                          $sq->where('user_id', $userId)
                             ->orWhereJsonContains('participants_data', $userEmail);
                      });
                })
                ->orWhereHas('examAttempts', function($q) use ($userId) {
                    $q->where('user_id', $userId);
                })
                ->orWhereIn('id', function($sub) use ($userId) {
                    $sub->select('tryout_id')
                        ->from('tryout_registrations')
                        ->where('user_id', $userId)
                        ->where('status', 'approved');
                });

                if ($isPremiumMember) {
                    $query->orWhere(function($q) {
                        $q->whereNotIn('type', ['akbar', 'adidaya'])
                          ->orWhereNull('type');
                    });
                }
            })
            ->withCount(['examAttempts as attempts_count' => function($q) use ($userId) {
                $q->where('user_id', $userId);
            }])
            ->when($request->search, fn($q, $s) => $q->where('title', 'like', "%{$s}%"))
            ->latest()
            ->paginate(9)
            ->withQueryString();

        $tryouts->getCollection()->transform(function ($tryout) use ($userId, $userEmail, $isPremiumMember) {
            $hasPremium = false;
            if ($isPremiumMember || $tryout->type === 'free' || !$tryout->is_paid) {
                $hasPremium = true;
            } else {
                $hasPremium = \App\Models\Transaction::where('tryout_id', $tryout->id)
                    ->whereIn('status', ['paid', 'success'])
                    ->where(function($sq) use ($userId, $userEmail) {
                        $sq->where('user_id', $userId)
                           ->orWhereJsonContains('participants_data', $userEmail);
                    })
                    ->exists();
            }

            $maxAttempts = $hasPremium ? 3 : 1;
            if ($tryout->type === 'akbar') {
                $maxAttempts = 1;
            }

            $tryout->user_access_type = ($tryout->type === 'free' || !$tryout->is_paid) ? 'Gratis (Full Akses)' : ($hasPremium ? 'Premium' : 'Gratis');
            $tryout->max_attempts = $maxAttempts;
            $tryout->remaining_attempts = max(0, $maxAttempts - $tryout->attempts_count);

            return $tryout;
        });

        return Inertia::render('User/Tryout/MyTryouts', [
            'tryouts' => $tryouts,
            'filters' => $request->only(['search']),
        ]);
    }

    public function historyDetail(Tryout $tryout)
    {
        $user = auth()->user();
        $hasPremium = $this->hasPremiumAccess($tryout);

        if ($tryout->is_paid && $tryout->price > 0) {
            $hasAttempt = ExamAttempt::where('user_id', $user->id)->where('tryout_id', $tryout->id)->exists();
            $isApproved = \App\Models\TryoutRegistration::where('user_id', $user->id)
                ->where('tryout_id', $tryout->id)
                ->where('status', 'approved')
                ->exists();

            if (!$hasPremium && !$hasAttempt && !$isApproved) {
                return redirect()->route('tryout.show', $tryout->id)
                    ->with('error', 'Akses ditolak. Selesaikan verifikasi gratis atau beli paket premium.');
            }
        }
        
        if ($tryout->type === 'akbar') {
            $attempt = ExamAttempt::where('user_id', $user->id)->where('tryout_id', $tryout->id)->latest()->first();
            if ($attempt) return redirect()->route('tryout.result', $attempt->id);
        }

        $attempts = ExamAttempt::where('user_id', $user->id)
            ->where('tryout_id', $tryout->id)
            ->orderBy('created_at', 'desc')
            ->get();

        $maxAttempts = $hasPremium ? 3 : 1;
        if ($tryout->type === 'akbar') {
            $maxAttempts = 1;
        }

        return Inertia::render('User/Tryout/HistoryDetail', [
            'tryout' => $tryout,
            'attempts' => $attempts,
            'hasFullAccess' => $hasPremium,
            'maxAttempts' => $maxAttempts 
        ]);
    }

    /**
     * Validasi Akses Pengerjaan
     */
    private function validateAccess(Tryout $tryout)
    {
        $user = auth()->user();
        $now = now();
        $hasPremium = $this->hasPremiumAccess($tryout);
        
        if ($tryout->started_at && $now->lt($tryout->started_at)) {
            $waktuBuka = \Carbon\Carbon::parse($tryout->started_at)->translatedFormat('d F Y H:i WIB');
            return [
                'allowed' => false, 
                'route' => 'tryout.history.detail', 
                'params' => $tryout->id, 
                'message' => "Tryout belum dibuka! Masa pengerjaan baru dimulai pada: {$waktuBuka}"
            ];
        }

        if ($tryout->end_date && $now->gt($tryout->end_date)) {
            $waktuTutup = \Carbon\Carbon::parse($tryout->end_date)->translatedFormat('d F Y H:i WIB');
            return [
                'allowed' => false, 
                'route' => 'tryout.history.detail', 
                'params' => $tryout->id, 
                'message' => "Masa pengerjaan Tryout ini sudah berakhir pada: {$waktuTutup}"
            ];
        }

        $maxAttempts = $hasPremium ? 3 : 1;
        if ($tryout->type === 'akbar') {
            $maxAttempts = 1;
        }

        $attemptsCount = ExamAttempt::where('user_id', $user->id)->where('tryout_id', $tryout->id)->count();

        if ($attemptsCount >= $maxAttempts) {
            return [
                'allowed' => false,
                'route' => 'tryout.history.detail',
                'params' => $tryout->id,
                'message' => "Anda sudah mencapai batas maksimal ($maxAttempts x) pengerjaan."
            ];
        }

        if (!$hasPremium && $attemptsCount == 0 && $tryout->is_paid && $tryout->price > 0) {
            $isApproved = \App\Models\TryoutRegistration::where('user_id', $user->id)
                ->where('tryout_id', $tryout->id)
                ->where('status', 'approved')
                ->exists();

            if (!$isApproved) {
                return [
                    'allowed' => false,
                    'route' => 'tryout.show',
                    'params' => $tryout->id,
                    'message' => "Akses ditolak. Pengajuan gratis Anda belum disetujui."
                ];
            }
        }

        return ['allowed' => true];
    }

    public function wait(Tryout $tryout)
    {
        $check = $this->validateAccess($tryout);
        if (!$check['allowed']) {
            return redirect()->route($check['route'], $check['params'] ?? $tryout->id)->with('error', $check['message']);
        }
        return Inertia::render('User/Tryout/Wait', ['tryout' => $tryout->loadCount('questions')]);
    }

    public function examBkn(Tryout $tryout)
    {
        $check = $this->validateAccess($tryout);
        if (!$check['allowed']) return redirect()->route($check['route'], $tryout->id)->with('error', $check['message']);
        
        $user = auth()->user();

        $attempt = ExamAttempt::where('user_id', $user->id)
            ->where('tryout_id', $tryout->id)
            ->whereNull('completed_at')
            ->first();

        if (!$attempt) {
            $attempt = ExamAttempt::create([
                'user_id' => $user->id,
                'tryout_id' => $tryout->id,
                'answers' => [],
                'twk_score' => 0,
                'tiu_score' => 0,
                'tkp_score' => 0,
                'total_score' => 0,
                'left_count' => 0,
                'completed_at' => null
            ]);
        }

        $durationSeconds = $this->getMaxDurationSeconds($tryout);
        $elapsedSeconds = now()->diffInSeconds($attempt->created_at, true); 
        $serverTimeLeft = (int) ($durationSeconds - $elapsedSeconds);

        if ($serverTimeLeft <= 0) {
            $maxEnd = Carbon::parse($attempt->created_at)->addSeconds($durationSeconds);
            $this->finalizeAttempt($attempt, $tryout, null, $maxEnd);
            return redirect()->route('tryout.history.detail', $tryout->id)->with('error', 'Waktu pengerjaan tryout telah habis.');
        }

        return Inertia::render('User/Tryout/ExamSheetBKN', [
            'tryout' => $tryout, 
            'questions' => $tryout->questions()->orderBy('order', 'asc')->get(), 
            'user' => $user,
            'attempt' => $attempt,
            'server_time_left' => $serverTimeLeft
        ]);
    }

    public function registerForm(Tryout $tryout)
    {
        $now = now();

        if ($tryout->registration_start_at && $now->lt($tryout->registration_start_at)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Pendaftaran untuk tryout ini belum dibuka.');
        }

        if ($tryout->registration_end_at && $now->gt($tryout->registration_end_at)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Pendaftaran untuk tryout ini telah ditutup.');
        }

        if ($tryout->end_date && $now->greaterThan($tryout->end_date)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Masa pengerjaan tryout ini telah berakhir.');
        }

        return Inertia::render('User/Tryout/Register', [
            'tryout' => $tryout
        ]);
    }

    public function ranking(\Illuminate\Http\Request $request)
    {
        $tryouts = \App\Models\Tryout::where('is_active', true)
            ->orderBy('created_at', 'desc')
            ->get(['id', 'title', 'category']);

        $leaderboard = collect([]);
        $selectedTryoutId = $request->tryout_id;

        if ($selectedTryoutId) {
            $query = \App\Models\ExamAttempt::with('user')
                ->where('tryout_id', $selectedTryoutId)
                ->whereNotNull('completed_at');

            $leaderboard = $query->get()
                ->groupBy('user_id')
                ->map(function ($attempts) {
                    return $attempts->sortByDesc('total_score')->first();
                })
                ->sortByDesc(function ($attempt) {
                    return sprintf('%03d%03d%03d%03d', 
                        $attempt->total_score, 
                        $attempt->tkp_score, 
                        $attempt->tiu_score, 
                        $attempt->twk_score
                    );
                })
                ->values() 
                ->map(function ($attempt, $index) {
                    $namaInstansi = $attempt->user->agency_name ?? 'Instansi belum diatur';

                    return [
                        'rank' => $index + 1, 
                        'user_name' => $attempt->user->name ?? 'Anonim', 
                        'instansi' => $namaInstansi,
                        'agency_name' => $namaInstansi, 
                        'province_code' => $attempt->user->province_code ?? null, 
                        'is_current_user' => $attempt->user_id === auth()->id(),
                        'total_score' => $attempt->total_score,
                        'twk_score' => $attempt->twk_score,
                        'tiu_score' => $attempt->tiu_score,
                        'tkp_score' => $attempt->tkp_score,
                        'is_passed' => $attempt->is_passed,
                    ];
                });
        }

        return \Inertia\Inertia::render('User/Ranking/Index', [
            'tryouts' => $tryouts,
            'leaderboard' => $leaderboard,
            'selectedTryoutId' => (int) $selectedTryoutId,
        ]);
    }

    public function exam(Tryout $tryout)
    {
        $check = $this->validateAccess($tryout);
        if (!$check['allowed']) return redirect()->route($check['route'], $tryout->id)->with('error', $check['message']);
        
        $user = auth()->user();

        $attempt = ExamAttempt::where('user_id', $user->id)
            ->where('tryout_id', $tryout->id)
            ->whereNull('completed_at')
            ->first();

        if (!$attempt) {
            $attempt = ExamAttempt::create([
                'user_id' => $user->id,
                'tryout_id' => $tryout->id,
                'answers' => [],
                'twk_score' => 0,
                'tiu_score' => 0,
                'tkp_score' => 0,
                'total_score' => 0,
                'left_count' => 0,
                'completed_at' => null
            ]);
        }

        $durationSeconds = $this->getMaxDurationSeconds($tryout);
        $elapsedSeconds = now()->diffInSeconds($attempt->created_at, true);
        $serverTimeLeft = (int) ($durationSeconds - $elapsedSeconds);

        if ($serverTimeLeft <= 0) {
            $maxEnd = Carbon::parse($attempt->created_at)->addSeconds($durationSeconds);
            $this->finalizeAttempt($attempt, $tryout, null, $maxEnd);
            return redirect()->route('tryout.history.detail', $tryout->id)->with('error', 'Waktu pengerjaan tryout telah habis.');
        }

        return Inertia::render('User/Tryout/ExamSheet', [
            'tryout' => $tryout, 
            'questions' => $tryout->questions()->orderBy('order', 'asc')->get(), 
            'user' => $user,
            'attempt' => $attempt,
            'server_time_left' => $serverTimeLeft
        ]);
    }   

    public function incrementPenalty(Tryout $tryout)
    {
        $attempt = ExamAttempt::where('user_id', auth()->id())
            ->where('tryout_id', $tryout->id)
            ->whereNull('completed_at')
            ->first();

        if ($attempt) {
            $attempt->increment('left_count');
            
            if ($attempt->left_count >= 3) {
                $this->finalizeAttempt($attempt, $tryout, null, now());
                return response()->json(['status' => 'kicked']);
            }
        }

        return response()->json(['status' => 'ok']);
    }

    /**
     * Memproses Pengumpulan Jawaban & Penilaian (SKD dan SKB)
     */
    public function finish(Request $request, Tryout $tryout)
    {
        $user = auth()->user();
        
        $attempt = ExamAttempt::where('user_id', $user->id)
            ->where('tryout_id', $tryout->id)
            ->whereNull('completed_at')
            ->first();

        if (!$attempt) {
            return redirect()->route('tryout.history.detail', $tryout->id)
                ->with('error', 'Sesi ujian Anda telah berakhir atau sudah tersimpan sebelumnya.');
        }

        $answers = $request->answers ?? [];
        $attempt = $this->finalizeAttempt($attempt, $tryout, $answers, now());
        
        return redirect()->route('tryout.result', $attempt->id);
    }

    public function history()
    {
        $userId = auth()->id();
        
        $attempts = ExamAttempt::where('user_id', $userId)
            ->with('tryout')
            ->orderBy('created_at', 'asc')
            ->get();

        $groupedAttempts = $attempts->groupBy('tryout_id');
        $processedAttempts = collect();

        foreach ($groupedAttempts as $tId => $group) {
            $number = 1;
            foreach ($group as $att) {
                $att->attempt_number = $number++;
                $processedAttempts->push($att);
            }
        }

        $attempts = $processedAttempts->sortByDesc('created_at')->values();

        $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65; 
        $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80; 
        $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

        $tryoutIds = $attempts->pluck('tryout_id')->unique();
        $firstAttemptsByTryout = collect();
        
        foreach ($tryoutIds as $tId) {
            $firstAttemptsByTryout[$tId] = ExamAttempt::where('tryout_id', $tId)
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('user_id')
                ->map->first();
        }

        $histories = $attempts->map(function ($attempt) use ($pgTwk, $pgTiu, $pgTkp, $firstAttemptsByTryout) {
            if ($attempt->tryout && $attempt->tryout->category === 'skb') {
                $attempt->is_passed = $attempt->total_score >= ($attempt->tryout->passing_grade ?? 0);
            } else {
                $attempt->is_passed = ($attempt->twk_score >= $pgTwk && $attempt->tiu_score >= $pgTiu && $attempt->tkp_score >= $pgTkp);
            }
            
            if ($attempt->attempt_number === 1) {
                $firstAttempts = $firstAttemptsByTryout[$attempt->tryout_id] ?? collect();
                $rank = 1;
                foreach ($firstAttempts as $userId => $firstAttempt) {
                    if ($userId === $attempt->user_id) continue;
                    if ($firstAttempt->total_score > $attempt->total_score) {
                        $rank++;
                    }
                }
                $attempt->rank = $rank;
            } else {
                $attempt->rank = null;
            }

            return $attempt;
        });

        $stats = [
            'total' => $histories->count(),
            'average_score' => $histories->count() > 0 ? round($histories->avg('total_score')) : 0,
            'passed' => $histories->where('is_passed', true)->count(),
        ];

        return Inertia::render('User/Tryout/History', [
            'histories' => $histories,
            'stats' => $stats
        ]);
    }

    /**
     * Menampilkan Halaman Hasil Pengerjaan (Support SKD dan SKB)
     */
    public function result(ExamAttempt $attempt)
    {
        if ($attempt->user_id !== auth()->id()) abort(403);
        
        $attempt->load(['tryout', 'tryout.questions']);
        $tryout = $attempt->tryout;

        $backUrl = ($tryout->type === 'akbar') 
            ? route('tryout-akbar.wait', $tryout->id) 
            : route('tryout.history.detail', $tryout->id); 

        $scoreDetails = [];
        $answers = is_string($attempt->answers) ? json_decode($attempt->answers, true) : ($attempt->answers ?? []);
        $materialScores = [];
        $rank = 1;
        $totalParticipants = 1;

        if ($tryout->category === 'skb') {
            $pgSkb = $tryout->passing_grade ?? 0;
            $isPassed = $attempt->total_score >= $pgSkb;
            
            $firstAttempts = ExamAttempt::where('tryout_id', $tryout->id)
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('user_id')
                ->map(function ($userAttempts) { return $userAttempts->first(); });

            $totalParticipants = $firstAttempts->count();
            
            foreach ($firstAttempts as $userId => $firstAttempt) {
                if ($userId === $attempt->user_id) continue;
                if ($firstAttempt->total_score > $attempt->total_score) {
                    $rank++;
                }
            }

            $scoreDetails = [
                ['category' => 'Kompetensi Bidang (SKB)', 'score' => $attempt->total_score, 'passing_grade' => $pgSkb, 'is_passed' => $isPassed]
            ];
            
            $materialScores['Kompetensi Bidang'] = [];
            foreach ($tryout->questions as $q) {
                $topic = $q->sub_category ?? 'Materi Umum'; 
                $ans = $answers[$q->id] ?? null;
                
                if (!isset($materialScores['Kompetensi Bidang'][$topic])) {
                    $materialScores['Kompetensi Bidang'][$topic] = ['score' => 0, 'max_score' => 0];
                }
                
                $materialScores['Kompetensi Bidang'][$topic]['max_score'] += 5;
                if ($ans !== null && strtoupper(trim((string)$ans)) === strtoupper(trim((string)$q->correct_answer))) {
                    $materialScores['Kompetensi Bidang'][$topic]['score'] += 5;
                }
            }
            $attempt->status = $isPassed ? 'lulus' : 'tidak_lulus';
            $attempt->is_passed = $isPassed;

        } else {
            $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65;
            $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80;
            $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

            $firstAttempts = ExamAttempt::where('tryout_id', $tryout->id)
                ->orderBy('created_at', 'asc')
                ->get()
                ->groupBy('user_id')
                ->map(function ($userAttempts) {
                    return $userAttempts->first(); 
                });

            $totalParticipants = $firstAttempts->count();

            $currentPassed = ($attempt->twk_score >= $pgTwk && $attempt->tiu_score >= $pgTiu && $attempt->tkp_score >= $pgTkp) ? 1 : 0;
            $currentScoreString = sprintf('%d-%03d-%03d-%03d-%03d', $currentPassed, $attempt->total_score, $attempt->tkp_score, $attempt->tiu_score, $attempt->twk_score);

            foreach ($firstAttempts as $userId => $firstAttempt) {
                if ($userId === $attempt->user_id) continue; 

                $isPassed = ($firstAttempt->twk_score >= $pgTwk && $firstAttempt->tiu_score >= $pgTiu && $firstAttempt->tkp_score >= $pgTkp) ? 1 : 0;
                $compareScoreString = sprintf('%d-%03d-%03d-%03d-%03d', $isPassed, $firstAttempt->total_score, $firstAttempt->tkp_score, $firstAttempt->tiu_score, $firstAttempt->twk_score);

                if (strcmp($compareScoreString, $currentScoreString) > 0) {
                    $rank++;
                }
            }

            $scoreDetails = [
                ['category' => 'Tes Wawasan Kebangsaan (TWK)', 'score' => $attempt->twk_score, 'passing_grade' => $pgTwk, 'is_passed' => $attempt->twk_score >= $pgTwk],
                ['category' => 'Tes Intelegensia Umum (TIU)', 'score' => $attempt->tiu_score, 'passing_grade' => $pgTiu, 'is_passed' => $attempt->tiu_score >= $pgTiu],
                ['category' => 'Tes Karakteristik Pribadi (TKP)', 'score' => $attempt->tkp_score, 'passing_grade' => $pgTkp, 'is_passed' => $attempt->tkp_score >= $pgTkp]
            ];

            $materialScores = ['TWK' => [], 'TIU' => [], 'TKP' => []];

            foreach ($tryout->questions as $q) {
                $topic = $q->sub_category ?? 'Umum'; 
                $ans = $answers[$q->id] ?? null;
                
                if (!isset($materialScores[$q->type][$topic])) {
                    $materialScores[$q->type][$topic] = ['score' => 0, 'max_score' => 0];
                }

                if ($q->type === 'TKP') {
                    $tkpScoreMap = is_string($q->tkp_scores) ? json_decode($q->tkp_scores, true) : $q->tkp_scores;
                    $materialScores[$q->type][$topic]['score'] += (int) ($tkpScoreMap[$ans] ?? 0);
                    $materialScores[$q->type][$topic]['max_score'] += 5; 
                } else {
                    $materialScores[$q->type][$topic]['max_score'] += 5;
                    if ($ans !== null && strtoupper(trim((string)$ans)) === strtoupper(trim((string)$q->correct_answer))) {
                        $materialScores[$q->type][$topic]['score'] += 5;
                    }
                }
            }

            $attempt->is_passed = $currentPassed == 1;
            $attempt->status = $attempt->is_passed ? 'lulus' : 'tidak_lulus';
        }

        $maxDurationLimit = $this->getMaxDurationSeconds($tryout);
        $durationSeconds = 0;

        if ($attempt->created_at && $attempt->completed_at) {
            $durationSeconds = (int) Carbon::parse($attempt->created_at)->diffInSeconds($attempt->completed_at, false);
        }

        if ($durationSeconds <= 0) {
            $durationSeconds = 45;
        } elseif ($durationSeconds > $maxDurationLimit) {
            $durationSeconds = $maxDurationLimit;
        }
        
        $totalQuestions = $tryout->questions()->count() ?? 110;
        
        $timeStats = [
            'total_seconds' => max(1, $durationSeconds),
            'average_seconds' => $totalQuestions > 0 ? max(0, floor($durationSeconds / $totalQuestions)) : 0,
            'total_questions' => $totalQuestions,
        ];

        $hasFullAccess = $this->hasPremiumAccess($tryout);

        return Inertia::render('User/Tryout/Result', [
            'attempt' => $attempt,
            'tryout' => $tryout,
            'totalScore' => $attempt->total_score,
            'scoreDetails' => $scoreDetails,
            'materialScores' => $materialScores, 
            'ranking' => ['rank' => $rank, 'total_participants' => $totalParticipants],
            'timeStats' => $timeStats,
            'backUrl' => $backUrl,
            'hasFullAccess' => $hasFullAccess 
        ]);
    }

    public function review(ExamAttempt $attempt) 
    {
        if ($attempt->user_id !== auth()->id()) abort(403);
        $attempt->load('tryout');

        if (!$this->hasPremiumAccess($attempt->tryout)) {
            return redirect()->route('tryout.result', $attempt->id)
                ->with('error', 'Pembahasan lengkap hanya tersedia untuk pengguna Premium. Silakan beli paket ini terlebih dahulu.');
        }

        $userAnswers = is_string($attempt->answers) ? json_decode($attempt->answers, true) : ($attempt->answers ?? []);
        $questions = $attempt->tryout->questions()->orderBy('order', 'asc')->get()->map(function ($q) use ($userAnswers) {
            $selected = $userAnswers[$q->id] ?? null;
            $q->user_answer = $selected; 
            $q->is_correct_user = $selected !== null && strtoupper(trim((string)$selected)) === strtoupper(trim((string)$q->correct_answer));

            $rawOptionImages = is_string($q->option_images) ? json_decode($q->option_images, true) : $q->option_images;
            $normalizedImages = [];
            if (is_array($rawOptionImages)) {
                foreach ($rawOptionImages as $k => $v) {
                    if (!empty($v)) {
                        $normalizedImages[strtolower(trim((string)$k))] = $v;
                    }
                }
            }
            $q->option_images = $normalizedImages;

            $rawOptions = is_string($q->options) ? json_decode($q->options, true) : ($q->options ?? []);
            if (is_array($rawOptions)) {
                foreach ($normalizedImages as $k => $v) {
                    if (!array_key_exists($k, $rawOptions) && !array_key_exists(strtoupper($k), $rawOptions)) {
                        $rawOptions[$k] = '';
                    }
                }
                $q->options = $rawOptions;
            }

            return $q;
        });

        return Inertia::render('User/Tryout/Review', [
            'attempt' => $attempt,
            'questions' => $questions,
            'tryout' => $attempt->tryout
        ]);
    }

    public function bundlingIndex()
    {
        $user = auth()->user();

        $archivedTryouts = Tryout::query()
            ->where('is_published', true) 
            ->where(function ($query) {
                $query->whereNotIn('type', ['akbar', 'adidaya'])
                      ->orWhereNull('type');
            })
            ->whereDoesntHave('transactions', function($q) use ($user) {
                $q->whereIn('status', ['paid', 'success'])
                  ->where(function($subQuery) use ($user) {
                      $subQuery->where('user_id', $user->id)
                               ->orWhereJsonContains('participants_data', $user->email);
                  });
            })
            ->select('id', 'title', 'price', 'end_date', 'created_at', 'category')
            ->orderBy('created_at', 'desc') 
            ->get();

        return Inertia::render('User/Bundling/Index', [
            'tryouts' => $archivedTryouts
        ]);
    }

    public function processBundlingCheckout(Request $request)
    {
        $request->validate([
            'tryout_ids' => 'required|array|min:3',
            'tryout_ids.*' => 'required|exists:tryouts,id',
            'payment_method' => 'required|in:wallet,midtrans'
        ]);

        $user = auth()->user();
        $tryouts = \App\Models\Tryout::whereIn('id', $request->tryout_ids)->get();
        $totalAmount = $tryouts->sum('price');
        $baseInvoice = 'BNDL-' . strtoupper(\Illuminate\Support\Str::random(10));

        if ($request->payment_method === 'wallet') {
            if ($user->balance < $totalAmount) {
                return back()->withErrors(['message' => 'Saldo dompet tidak mencukupi untuk membeli paket bundling ini.']);
            }

            \Illuminate\Support\Facades\DB::transaction(function () use ($user, $tryouts, $totalAmount, $baseInvoice) {
                $user->decrement('balance', $totalAmount);
                
                \App\Models\WalletTransaction::create([
                    'user_id' => $user->id, 
                    'type' => 'debit', 
                    'amount' => $totalAmount, 
                    'description' => 'Pembelian Bundling Tryout (' . $tryouts->count() . ' item)', 
                    'status' => 'success', 
                    'proof_payment' => 'WALLET-SYSTEM'
                ]);
                
                foreach ($tryouts as $tryout) {
                    \App\Models\Transaction::create([
                        'user_id' => $user->id, 
                        'tryout_id' => $tryout->id, 
                        'invoice_code' => $baseInvoice . '-' . $tryout->id, 
                        'unit_price' => $tryout->price, 
                        'qty' => 1, 
                        'amount' => $tryout->price, 
                        'participants_data' => [$user->email], 
                        'status' => 'paid',
                        'metadata' => [
                            'is_bundling' => true,
                            'bundle_group' => $baseInvoice, 
                            'base_price' => $tryout->price
                        ]
                    ]);
                }
            });

            return redirect()->route('tryout.index', ['tab' => 'my_tryouts'])
                ->with('tryout_popup', 'Silahkan akses tryout pada tab Milik Saya.');
        }

        $transaction = \App\Models\Transaction::create([
            'user_id' => $user->id, 
            'tryout_id' => $tryouts->first()->id, 
            'invoice_code' => $baseInvoice, 
            'unit_price' => $totalAmount, 
            'qty' => 1, 
            'amount' => $totalAmount, 
            'participants_data' => [$user->email], 
            'status' => 'pending', 
            'metadata' => [
                'is_bundling' => true,
                'bundled_tryout_ids' => $request->tryout_ids, 
                'base_price' => $totalAmount
            ]
        ]);

        return redirect()->route('checkout.show', $transaction->id);
    }

    public function progress()
    {
        $user = auth()->user();
        
        $attempts = \App\Models\ExamAttempt::with('tryout.questions')
            ->where('user_id', $user->id)
            ->whereNotNull('completed_at')
            ->orderBy('created_at', 'asc')
            ->get();

        $categories = [];
        $seriesMain = [
            'total' => [], 'twk' => [], 'tiu' => [], 'tkp' => []
        ];
        $subtests = [];

        foreach ($attempts as $idx => $attempt) {
            $title = $attempt->tryout->title ?? ('Tryout ' . ($idx + 1));
            $shortTitle = \Illuminate\Support\Str::limit($title, 15);
            
            $label = in_array($shortTitle, $categories) ? $shortTitle . ' (V'.($idx+1).')' : $shortTitle;
            $categories[] = $label;

            $seriesMain['total'][] = $attempt->total_score;
            
            if ($attempt->tryout && $attempt->tryout->category === 'skb') {
                $seriesMain['twk'][] = 0;
                $seriesMain['tiu'][] = 0;
                $seriesMain['tkp'][] = 0;
            } else {
                $seriesMain['twk'][] = $attempt->twk_score;
                $seriesMain['tiu'][] = $attempt->tiu_score;
                $seriesMain['tkp'][] = $attempt->tkp_score;
            }

            $answers = is_string($attempt->answers) ? json_decode($attempt->answers, true) : ($attempt->answers ?? []);
            $tryoutQuestions = $attempt->tryout->questions ?? [];

            $subtestScore = ['TWK' => [], 'TIU' => [], 'TKP' => []];
            
            if ($attempt->tryout && $attempt->tryout->category === 'skb') {
                $subtestScore = ['Kompetensi Bidang' => []];
            }

            foreach ($tryoutQuestions as $q) {
                $topic = $q->sub_category ?? $q->materi ?? $q->topic ?? 'Umum'; 
                $ans = $answers[$q->id] ?? null;
                
                $catType = ($attempt->tryout && $attempt->tryout->category === 'skb') ? 'Kompetensi Bidang' : $q->type;

                if (!isset($subtestScore[$catType][$topic])) {
                    $subtestScore[$catType][$topic] = 0;
                }

                if ($q->type === 'TKP' && (!isset($attempt->tryout->category) || $attempt->tryout->category !== 'skb')) {
                    $tkpScoreMap = is_string($q->tkp_scores) ? json_decode($q->tkp_scores, true) : $q->tkp_scores;
                    $subtestScore[$catType][$topic] += (int) ($tkpScoreMap[$ans] ?? 0);
                } else {
                    if ($ans !== null && strtoupper(trim((string)$ans)) === strtoupper(trim((string)$q->correct_answer))) {
                        $subtestScore[$catType][$topic] += 5;
                    }
                }
            }

            $subtests[$label] = $subtestScore;
        }

        return \Inertia\Inertia::render('User/Analytics/Index', [
            'chartData' => [
                'categories' => $categories,
                'main' => $seriesMain,
                'subtests' => $subtests
            ]
        ]);
    }

    public function leaderboard(Request $request, Tryout $tryout)
    {
        if (!$this->hasPremiumAccess($tryout)) {
            return redirect()->route('tryout.history.detail', $tryout->id)
                ->with('error', 'Papan Peringkat hanya tersedia untuk pengguna berbayar (Premium). Silakan beli paket ini terlebih dahulu.');
        }

        $maxSeconds = $this->getMaxDurationSeconds($tryout);
        $cutoffTime = now()->subSeconds($maxSeconds);

        $abandonedAttempts = ExamAttempt::where('tryout_id', $tryout->id)
            ->whereNull('completed_at')
            ->where('created_at', '<=', $cutoffTime)
            ->get();

        if ($abandonedAttempts->isNotEmpty()) {
            $tryout->loadMissing('questions');
            foreach ($abandonedAttempts as $abandoned) {
                $forcedEnd = Carbon::parse($abandoned->created_at)->addSeconds($maxSeconds);
                $this->finalizeAttempt($abandoned, $tryout, null, $forcedEnd);
            }
        }

        $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65; 
        $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80; 
        $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

        $allAttempts = ExamAttempt::with('user')
            ->where('tryout_id', $tryout->id)
            ->whereNotNull('completed_at')
            ->orderBy('created_at', 'asc')
            ->get();

        $firstAttempts = $allAttempts->groupBy('user_id')->map->first()->values();

        $rankings = $firstAttempts->map(function($a) use ($pgTwk, $pgTiu, $pgTkp, $tryout, $maxSeconds) {
            $isPassed = false;
            if ($tryout->category === 'skb') {
                $isPassed = $a->total_score >= ($tryout->passing_grade ?? 0);
            } else {
                $isPassed = ($a->twk_score >= $pgTwk && $a->tiu_score >= $pgTiu && $a->tkp_score >= $pgTkp);
            }

            $rawDuration = $a->created_at
                ? max(1, (int) Carbon::parse($a->created_at)->diffInSeconds($a->completed_at ?? $a->updated_at ?? $a->created_at, false))
                : $maxSeconds;

            $cappedDuration = min($rawDuration, $maxSeconds);

            return [
                'id' => $a->id,
                'user_id' => $a->user_id,
                'name' => $a->user ? $a->user->name : 'User', 
                'agency_name' => $a->user ? ($a->user->agency_name ?? $a->user->instansi) : 'Instansi belum diatur', 
                'province_code' => $a->user ? $a->user->province_code : null,
                'score' => $a->total_score, 
                'twk' => $a->twk_score, 
                'tiu' => $a->tiu_score, 
                'tkp' => $a->tkp_score, 
                'is_passed' => $isPassed, 
                'duration' => $cappedDuration,
                'is_me' => $a->user_id === auth()->id()
            ];
        });
        
        if ($tryout->category === 'skb') {
            $rankings = $rankings->sort(function ($a, $b) {
                if ($a['score'] !== $b['score']) {
                    return $b['score'] <=> $a['score'];
                }
                return $a['duration'] <=> $b['duration'];
            })->values();
        } else {
            $rankings = $rankings->sort(function ($a, $b) {
                $scoreA = sprintf('%03d%03d%03d%03d', $a['score'], $a['tkp'], $a['tiu'], $a['twk']);
                $scoreB = sprintf('%03d%03d%03d%03d', $b['score'], $b['tkp'], $b['tiu'], $b['twk']);

                $cmp = strcmp($scoreB, $scoreA);
                if ($cmp !== 0) {
                    return $cmp;
                }
                return $a['duration'] <=> $b['duration'];
            })->values();
        }

        return Inertia::render('User/Tryout/Leaderboard', [
            'tryout' => $tryout, 
            'rankings' => $rankings, 
            'my_rank' => $rankings->firstWhere('is_me', true),
            'filters' => ['scope' => 'nasional', 'search' => '']
        ]);
    }

    public function certificate(ExamAttempt $attempt)
    {
        if ($attempt->user_id !== auth()->id()) abort(403);
        $attempt->load(['user', 'tryout']);

        if (!$this->hasPremiumAccess($attempt->tryout)) {
            return redirect()->route('tryout.result', $attempt->id)
                ->with('error', 'Sertifikat hanya tersedia untuk pengguna berbayar (Premium). Silakan beli paket ini terlebih dahulu.');
        }

        $isPassed = false;
        
        if ($attempt->tryout->category === 'skb') {
            $isPassed = $attempt->total_score >= ($attempt->tryout->passing_grade ?? 0);
        } else {
            $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65; 
            $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80; 
            $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;
            
            $isPassed = (
                $attempt->twk_score >= $pgTwk && 
                $attempt->tiu_score >= $pgTiu && 
                $attempt->tkp_score >= $pgTkp
            );
        }

        return view('pdf.certificate', [
            'attempt' => $attempt, 
            'isPassed' => $isPassed
        ]);
    }

    public function collectiveRegister(Tryout $tryout)
    {
        $now = now();

        if ($tryout->registration_start_at && $now->lt($tryout->registration_start_at)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Pendaftaran untuk tryout ini belum dibuka.');
        }

        if ($tryout->registration_end_at && $now->gt($tryout->registration_end_at)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Pendaftaran untuk tryout ini telah ditutup.');
        }

        if ($tryout->end_date && $now->greaterThan($tryout->end_date)) {
            return redirect()->route('tryout.show', $tryout->id)
                ->with('error', 'Masa pengerjaan tryout ini telah berakhir.');
        }

        return Inertia::render('User/Tryout/CollectiveRegister', ['tryout' => $tryout]);
    }

    public function checkEmail(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'tryout_id' => 'required|exists:tryouts,id'
        ]);

        $user = \App\Models\User::where('email', $request->email)->first();

        if (!$user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Email belum terdaftar di aplikasi.'
            ], 404);
        }

        $hasPurchased = \App\Models\Transaction::where('user_id', $user->id)
            ->where('tryout_id', $request->tryout_id)
            ->whereIn('status', ['paid', 'success'])
            ->exists();

        if ($hasPurchased) {
            return response()->json([
                'status' => 'already_purchased',
                'message' => 'Email ini sudah memiliki tryout ini.'
            ], 400); 
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Email tersedia.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ]
        ], 200);
    }

    public function checkVoucher(Request $request)
    {
        $code = trim($request->voucher_code);
        if (!$code) {
            return response()->json(['valid' => false, 'message' => 'Kode tidak boleh kosong.']);
        }

        $referrer = User::where('affiliate_code', $code)->first();

        if (!$referrer) {
            return response()->json(['valid' => false, 'message' => 'Kode voucher tidak valid / tidak terdaftar.']);
        }

        if ($referrer->id === auth()->id()) {
            return response()->json(['valid' => false, 'message' => 'Anda tidak dapat menggunakan kode afiliasi milik sendiri.']);
        }

        return response()->json(['valid' => true, 'message' => 'Kode valid.']);
    }

    public function showSkb($slug)
    {
        $user = auth()->user();
        $isPremiumMember = $user->membership_expires_at && now()->lt($user->membership_expires_at);

        $category = SkbCategory::where('slug', $slug)
            ->where('is_active', true)
            ->firstOrFail();

        $tryouts = Tryout::withCount('questions')
            ->where('category', 'skb')
            ->where('skb_category_id', $category->id)
            ->where('is_published', true)
            ->latest()
            ->get()
            ->map(function ($tryout) use ($user, $isPremiumMember) {
                $hasPurchased = $isPremiumMember || Transaction::where('tryout_id', $tryout->id)
                    ->whereIn('status', ['paid', 'success'])
                    ->where(function ($query) use ($user) {
                        $query->where('user_id', $user->id)
                              ->orWhereJsonContains('participants_data', $user->email);
                    })
                    ->exists();

                $isApproved = TryoutRegistration::where('user_id', $user->id)
                    ->where('tryout_id', $tryout->id)
                    ->where('status', 'approved')
                    ->exists();

                return [
                    'id'              => $tryout->id,
                    'title'           => $tryout->title,
                    'description'     => $tryout->description,
                    'duration'        => $tryout->duration,
                    'total_questions' => $tryout->questions_count,
                    'questions_count' => $tryout->questions_count,
                    'price'           => (float) $tryout->price,
                    'is_paid'         => (bool) $tryout->is_paid,
                    'is_purchased'    => $hasPurchased || $isApproved || !$tryout->is_paid || $tryout->price <= 0,
                ];
            });

        return Inertia::render('User/Tryout/ShowSkb', [
            'category' => $category,
            'tryouts'  => $tryouts,
        ]);
    }

    public function reportQuestion(\Illuminate\Http\Request $request)
    {
        $request->validate([
            'question_id' => 'required|exists:questions,id',
            'reason' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
        ]);

        \App\Models\QuestionReport::create([
            'user_id' => auth()->id(),
            'question_id' => $request->question_id,
            'reason' => $request->reason,
            'description' => $request->description,
            'status' => 'pending',
        ]);

        return back()->with('success', 'Laporan berhasil dikirim. Terima kasih atas masukan Anda!');
    }
}