<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Tryout;
use App\Models\ExamAttempt;
use App\Models\Question;
use App\Models\User;
use App\Models\SkbCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

class TryoutManagerController extends Controller
{
    public function index(Request $request)
    {
        $query = Tryout::query()->withCount('questions');

        $query->where(function ($q) {
            $q->whereNotIn('type', ['adidaya', 'akbar'])
              ->orWhereNull('type');
        });

        if ($request->filled('category') && in_array($request->category, ['skd', 'skb'])) {
            if ($request->category === 'skd') {
                $query->where(function ($q) {
                    $q->where('category', 'skd')->orWhereNull('category');
                });
            } else {
                $query->where('category', 'skb');
            }
        }

        if ($request->filled('search')) {
            $query->where('title', 'like', '%' . $request->search . '%');
        }

        $tryouts = $query->latest()->get()->map(function ($tryout) {
            if (empty($tryout->category)) {
                $tryout->category = 'skd';
            }
            return $tryout;
        });

        return Inertia::render('Admin/Tryout/Index', [
            'tryouts' => $tryouts,
            'filters' => [
                'search'   => $request->search,
                'category' => $request->category,
            ],
        ]);
    }

    // ==================================================================
    // 1. KELOLA FORMASI SKB (MASTER - UNTUK HALAMAN INDEX USER)
    // ==================================================================
    public function indexSkb(Request $request)
    {
        $categories = SkbCategory::withCount(['tryouts' => function ($q) {
            $q->where('category', 'skb');
        }])->latest()->get();

        return Inertia::render('Admin/Tryout/IndexSkb', [
            'categories' => $categories,
        ]);
    }

    public function storeSkbCategory(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'icon'        => 'required|string|max:20',
            'description' => 'nullable|string|max:500',
            'is_active'   => 'boolean',
        ]);

        $slug = Str::slug($validated['name']);
        $originalSlug = $slug;
        $counter = 1;
        while (SkbCategory::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        SkbCategory::create([
            'name'        => $validated['name'],
            'slug'        => $slug,
            'icon'        => $validated['icon'],
            'description' => $validated['description'] ?? null,
            'is_active'   => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Formasi SKB berhasil ditambahkan!');
    }

    public function updateSkbCategory(Request $request, $id)
    {
        $category = SkbCategory::findOrFail($id);

        $validated = $request->validate([
            'name'        => 'required|string|max:255',
            'icon'        => 'required|string|max:20',
            'description' => 'nullable|string|max:500',
            'is_active'   => 'boolean',
        ]);

        $slug = Str::slug($validated['name']);
        $originalSlug = $slug;
        $counter = 1;
        while (SkbCategory::where('slug', $slug)->where('id', '!=', $id)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        $category->update([
            'name'        => $validated['name'],
            'slug'        => $slug,
            'icon'        => $validated['icon'],
            'description' => $validated['description'] ?? null,
            'is_active'   => $request->boolean('is_active'),
        ]);

        return back()->with('success', 'Formasi SKB berhasil diperbarui!');
    }

    public function destroySkbCategory($id)
    {
        $category = SkbCategory::findOrFail($id);
        $category->delete();

        return back()->with('success', 'Formasi SKB berhasil dihapus.');
    }

    // ==================================================================
    // 2. KELOLA PAKET TRYOUT PER FORMASI SKB (DETAIL - UNTUK SHOW USER)
    // ==================================================================
    public function manageSkbPackages($slug)
    {
        $category = SkbCategory::where('slug', $slug)->firstOrFail();

        $packages = Tryout::withCount('questions')
            ->where('category', 'skb')
            ->where('skb_category_id', $category->id)
            ->latest()
            ->get()
            ->map(function ($pkg) {
                return [
                    'id'              => $pkg->id,
                    'title'           => $pkg->title,
                    'duration'        => $pkg->duration,
                    'price'           => $pkg->price,
                    'questions_count' => $pkg->questions_count,
                    'is_active'       => (bool) $pkg->is_published,
                ];
            });

        return Inertia::render('Admin/Tryout/ShowSkb', [
            'category' => $category,
            'packages' => $packages,
        ]);
    }

    public function storeSkbPackage(Request $request, $slug)
    {
        $category = SkbCategory::where('slug', $slug)->firstOrFail();

        $validated = $request->validate([
            'title'     => 'required|string|max:255',
            'duration'  => 'required|integer|min:1',
            'price'     => 'required|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $isPublished = $request->boolean('is_active');
        $isPaid = $validated['price'] > 0;

        Tryout::create([
            'skb_category_id' => $category->id,
            'title'           => $validated['title'],
            'duration'        => $validated['duration'],
            'price'           => $validated['price'],
            'is_paid'         => $isPaid,
            'category'        => 'skb',
            'type'            => $isPaid ? 'freemium' : 'free',
            'is_published'    => $isPublished,
            'published_at'    => $isPublished ? Carbon::now() : null,
        ]);

        return back()->with('success', 'Paket Tryout SKB berhasil ditambahkan!');
    }

    public function updateSkbPackage(Request $request, $packageId)
    {
        $tryout = Tryout::findOrFail($packageId);

        $validated = $request->validate([
            'title'     => 'required|string|max:255',
            'duration'  => 'required|integer|min:1',
            'price'     => 'required|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $isPublished = $request->boolean('is_active');
        $publishedAt = $tryout->published_at;

        if ($isPublished && !$publishedAt) {
            $publishedAt = Carbon::now();
        } elseif (!$isPublished) {
            $publishedAt = null;
        }

        $isPaid = $validated['price'] > 0;

        $tryout->update([
            'title'        => $validated['title'],
            'duration'     => $validated['duration'],
            'price'        => $validated['price'],
            'is_paid'      => $isPaid,
            'type'         => $isPaid ? ($tryout->type === 'paid' ? 'paid' : 'freemium') : 'free',
            'is_published' => $isPublished,
            'published_at' => $publishedAt,
        ]);

        return back()->with('success', 'Paket Tryout SKB berhasil diperbarui!');
    }

    public function destroySkbPackage($packageId)
    {
        $tryout = Tryout::findOrFail($packageId);
        $tryout->delete();

        return back()->with('success', 'Paket Tryout SKB berhasil dihapus.');
    }

    // ==================================================================
    // CRUD TRYOUT UMUM (SKD & SKB)
    // ==================================================================
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title'                 => 'required|string|max:255',
            'duration'              => 'required|integer|min:1',
            'description'           => 'nullable|string',
            'access_type'           => 'nullable|in:free,freemium,paid',
            'type'                  => 'nullable|in:free,freemium,paid,general',
            'is_paid'               => 'nullable|boolean',
            'price'                 => 'nullable|numeric|min:0',
            'category'              => 'required|in:skd,skb',
            'passing_grade'         => 'nullable|integer|min:0',
            'is_published'          => 'boolean',
            'registration_start_at' => 'nullable|date',
            'registration_end_at'   => 'nullable|date|after_or_equal:registration_start_at',
            'started_at'            => 'nullable|date',
            'end_date'              => 'nullable|date|after_or_equal:started_at',
        ]);

        $accessType = $request->input('access_type')
            ?? (in_array($request->input('type'), ['free', 'freemium', 'paid'])
                ? $request->input('type')
                : ($request->boolean('is_paid') ? 'freemium' : 'free'));

        if ($accessType !== 'free' && ($validated['price'] ?? 0) <= 0) {
            return back()->withErrors([
                'price' => 'Harga paket wajib diisi lebih dari Rp 0 untuk tipe Freemium atau Berbayar.'
            ]);
        }

        $validated['type']         = $accessType;
        $validated['is_paid']      = $accessType !== 'free';
        $validated['price']        = $accessType === 'free' ? 0 : ($validated['price'] ?? 0);
        $validated['is_published'] = $request->boolean('is_published');

        if ($validated['is_published']) {
            $validated['published_at'] = Carbon::now();
        }

        unset($validated['access_type']);

        Tryout::create($validated);

        return back()->with('message', 'Paket Tryout berhasil ditambahkan!');
    }

    public function update(Request $request, Tryout $tryout)
    {
        $validated = $request->validate([
            'title'                 => 'required|string|max:255',
            'duration'              => 'required|integer|min:1',
            'description'           => 'nullable|string',
            'access_type'           => 'nullable|in:free,freemium,paid',
            'type'                  => 'nullable|in:free,freemium,paid,general',
            'is_paid'               => 'nullable|boolean',
            'price'                 => 'nullable|numeric|min:0',
            'category'              => 'required|in:skd,skb',
            'passing_grade'         => 'nullable|integer|min:0',
            'is_published'          => 'boolean',
            'registration_start_at' => 'nullable|date',
            'registration_end_at'   => 'nullable|date|after_or_equal:registration_start_at',
            'started_at'            => 'nullable|date',
            'end_date'              => 'nullable|date|after_or_equal:started_at',
        ]);

        $accessType = $request->input('access_type')
            ?? (in_array($request->input('type'), ['free', 'freemium', 'paid'])
                ? $request->input('type')
                : ($request->boolean('is_paid') ? 'freemium' : 'free'));

        if ($accessType !== 'free' && ($validated['price'] ?? 0) <= 0) {
            return back()->withErrors([
                'price' => 'Harga paket wajib diisi lebih dari Rp 0 untuk tipe Freemium atau Berbayar.'
            ]);
        }

        $validated['type']         = $accessType;
        $validated['is_paid']      = $accessType !== 'free';
        $validated['price']        = $accessType === 'free' ? 0 : ($validated['price'] ?? 0);
        $validated['is_published'] = $request->boolean('is_published');

        if ($validated['is_published'] && !$tryout->published_at) {
            $validated['published_at'] = Carbon::now();
        } elseif (!$validated['is_published']) {
            $validated['published_at'] = null;
        }

        unset($validated['access_type']);

        $tryout->update($validated);

        return back()->with('message', 'Paket Tryout berhasil diperbarui!');
    }

    public function destroy(Tryout $tryout)
    {
        $tryout->delete();
        return back()->with('message', 'Paket Tryout berhasil dihapus.');
    }

    // ==================================================================
    // BOT PESERTA FIKTIF, HASIL & KALKULASI ULANG
    // ==================================================================
    public function getDummies($id)
    {
        $dummies = ExamAttempt::where('tryout_id', $id)
            ->whereHas('user', function ($q) {
                $q->where('email', 'like', 'bot_%');
            })
            ->join('users', 'exam_attempts.user_id', '=', 'users.id')
            ->select('exam_attempts.*', 'users.name', 'users.email', 'users.agency_name')
            ->orderBy('exam_attempts.total_score', 'desc')
            ->get();

        return response()->json($dummies);
    }

    public function clearDummies($id)
    {
        $userIds = ExamAttempt::where('tryout_id', $id)
            ->whereHas('user', function ($q) {
                $q->where('email', 'like', 'bot_%');
            })->pluck('user_id');

        ExamAttempt::where('tryout_id', $id)->whereIn('user_id', $userIds)->delete();
        User::whereIn('id', $userIds)->delete();

        return back()->with('success', 'Semua peserta bot berhasil dihapus dari Tryout ini!');
    }

    public function generateDummies(Request $request, $id)
    {
        $request->validate([
            'amount' => 'required|integer|min:1|max:500'
        ]);

        $tryout = Tryout::withCount('questions')->findOrFail($id);
        $amount = $request->amount;

        $maleFirstNames = [
            'Rayhan', 'Rafandra', 'Arka', 'Kenzie', 'Alaric', 'Zayn', 'Athalla', 'Keane', 'Rafa', 'Arsenio',
            'Fabian', 'Keenan', 'Fathan', 'Zafran', 'Arkana', 'Azriel', 'Gavriel', 'Rafaeyza', 'Alby', 'Khalif',
            'Malik', 'Rafka', 'Zidan', 'Akhtar', 'Alvaro', 'Cavin', 'Davian', 'Elvano', 'Fadhlan', 'Gibran',
            'Haidar', 'Ibrahim', 'Javier', 'Kaivan', 'Lionel', 'Mahesa', 'Nizam', 'Ozil', 'Pradipta', 'Qaisar',
            'Rasya', 'Shaka', 'Tristan', 'Uwais', 'Varo', 'Xander', 'Yazid', 'Zavier', 'Abimanyu', 'Adhitama',
            'Aksara', 'Althaf', 'Arsakha', 'Banyu', 'Cakra', 'Danendra', 'Dirga', 'Eshan', 'Faiz', 'Hafizhan',
            'Kalandra', 'Langit', 'Moreno', 'Narendra', 'Rafassya', 'Rakha', 'Rayyan', 'Sabian', 'Tariq', 'Valen',
            'Yafie', 'Zayyan', 'Aldrich', 'Arvino', 'Bastian', 'Daren', 'Ezra', 'Fathir', 'Ghifari', 'Izzat',
            'Juna', 'Kayden', 'Lintang', 'Mikail', 'Nabil', 'Qiano', 'Rehan', 'Syafiq', 'Tsaqif', 'Virza',
            'Zulfan', 'Azzam', 'Ghazi', 'Athar', 'Arkan', 'Azka', 'Farel', 'Haikal', 'Raditya', 'Rifqi',
            'Naufal', 'Daffa', 'Bagas', 'Farhan', 'Gilang', 'Reyhan', 'Arya', 'Ilham', 'Rizky', 'Dimas',
            'Kevin', 'Aditya', 'Fikri', 'Zaki', 'Hafizh', 'Rangga', 'Satria', 'Galih', 'Iqbal', 'Wildan'
        ];

        $maleMiddleNames = [
            'Alfarizi', 'Maulana', 'Putra', 'Rizky', 'Aditya', 'Pratama', 'Akbar', 'Fadhil', 'Hafiz', 'Naufal',
            'Zaki', 'Daffa', 'Rafi', 'Bagas', 'Farhan', 'Gilang', 'Arya', 'Ilham', 'Dimas', 'Fikri',
            'Rangga', 'Satria', 'Yoga', 'Bima', 'Fahmi', 'Galih', 'Taufik', 'Iqbal', 'Irfan', 'Hilmi',
            'Lukman', 'Faisal', 'Ridho', 'Yusuf', 'Wahyu', 'Agung', 'Reza', 'Alvin', 'Evan', 'Bintang',
            'Gavin', 'Jason', 'Leon', 'Rafael', 'Reynaldi', 'Azzam', 'Syahrul', 'Zulfikar', 'Khairul', 'Fadli',
            'Hanif', 'Raihan', 'Ghazi', 'Athar', 'Arkan', 'Azka', 'Danis', 'Elang', 'Farel', 'Gibran',
            'Haikal', 'Ihsan', 'Kresna', 'Lutfi', 'Noval', 'Panji', 'Raditya', 'Rifqi', 'Salman', 'Wildan',
            'Keenan', 'Zafran', 'Alvaro', 'Javier', 'Nizam', 'Rasya', 'Tristan', 'Yazid', 'Zavier', 'Eshan'
        ];

        // 260 nama belakang laki-laki unik (tidak ada yang sama dengan daftar perempuan)
        $maleLastNames = [
            'Alfarizqi', 'Maheswara', 'Pratama', 'Wijaya', 'Saputra', 'Kusuma', 'Ramadhan', 'Nugraha', 'Syahputra', 'Dirgantara',
            'Pradipta', 'Baskara', 'Wibowo', 'Herlambang', 'Purnama', 'Permana', 'Santoso', 'Kurniawan', 'Firmansyah', 'Setiawan',
            'Hidayat', 'Gunawan', 'Adhitama', 'Narendra', 'Mahardika', 'Erlangga', 'Bramantyo', 'Suryaputra', 'Dewantara', 'Daniswara',
            'Yudhistira', 'Pangestu', 'Ardiansyah', 'Febriansyah', 'Octavian', 'Akbar', 'Rizqullah', 'Fadhlurrahman', 'Firdaus', 'Hakim',
            'Maulana', 'Iskandar', 'Putra', 'Anggara', 'Prawira', 'Sanjaya', 'Perdana', 'Satria', 'Darmawan', 'Prakoso',
            'Abipraya', 'Adibrata', 'Adiguna', 'Adinata', 'Adiputra', 'Aditya', 'Adiwijaya', 'Afriansyah', 'Agustian', 'Alamsyah',
            'Aldiansyah', 'Alfiansyah', 'Alghifari', 'Alifian', 'Alamsah', 'Amrullah', 'Andika', 'Andriansyah', 'Anugrah', 'Apriansyah',
            'Ardhana', 'Ardianto', 'Arifin', 'Aritonang', 'Armansyah', 'Arsya', 'Aryaputra', 'Assegaf', 'Athaillah', 'Atmaja',
            'Atmajaya', 'Azhari', 'Aziz', 'Bachtiar', 'Bagaskara', 'Baharuddin', 'Baihaqi', 'Bakti', 'Bambang', 'Banjarnahor',
            'Barus', 'Basuki', 'Batubara', 'Bayuaji', 'Bhaskara', 'Bimasakti', 'Bintoro', 'Budiman', 'Budiyanto', 'Cahyadi',
            'Cahyo', 'Cakrawala', 'Chairul', 'Damanik', 'Damara', 'Dananjaya', 'Darma', 'Darmadi', 'Darmanto', 'Darnawan',
            'Darussalam', 'Desmond', 'Devandra', 'Dharma', 'Dharmawan', 'Dimas', 'Dinata', 'Diputra', 'Djaja', 'Djojonegoro',
            'Dwiputra', 'Effendi', 'Ekayana', 'Elang', 'Emirsyah', 'Endrawan', 'Erawan', 'Fadhil', 'Fadillah', 'Fahlevi',
            'Fahrezi', 'Fajar', 'Fajri', 'Fakhri', 'Falah', 'Farid', 'Faruq', 'Fathoni', 'Fauzan', 'Fauzi',
            'Febrian', 'Ferdiansyah', 'Fikri', 'Firdausi', 'Fitrianto', 'Gani', 'Ginting', 'Gozali', 'Gultom', 'Gunadi',
            'Gunanjar', 'Habibi', 'Hadi', 'Hadiningrat', 'Hadiwijaya', 'Hafidz', 'Halim', 'Hamzah', 'Handoko', 'Hanafi',
            'Harahap', 'Hardiansyah', 'Hardianto', 'Hariyanto', 'Hartanto', 'Hartono', 'Haryadi', 'Haryanto', 'Hasan', 'Hasibuan',
            'Hasyim', 'Hendrawan', 'Hendri', 'Hermawan', 'Hernawan', 'Hidayatullah', 'Himawan', 'Husain', 'Hutabarat', 'Hutagalung',
            'Hutapea', 'Ibrahim', 'Ikhsan', 'Ilham', 'Imam', 'Indra', 'Indrawan', 'Irawan', 'Irfan', 'Irwansyah',
            'Ismail', 'Isnaini', 'Izzuddin', 'Jaelani', 'Jatmiko', 'Jaya', 'Jayadi', 'Johan', 'Junaedi', 'Junaidi',
            'Kamil', 'Kardiansyah', 'Khairullah', 'Kholik', 'Kosasih', 'Kresna', 'Kristianto', 'Kurnia', 'Kurniadi', 'Kusnadi',
            'Kusumawardana', 'Laksmana', 'Laksono', 'Latief', 'Lesmana', 'Lestarianto', 'Limbong', 'Lubis', 'Lumbantobing', 'Mahfud',
            'Mangkunegara', 'Manullang', 'Manurung', 'Mardiansyah', 'Marpaung', 'Martadinata', 'Miftah', 'Mubarok', 'Muchtar', 'Muhaimin',
            'Muhammad', 'Mulyadi', 'Mulyana', 'Munandar', 'Mustofa', 'Muzakki', 'Nababan', 'Nadapdap', 'Nainggolan', 'Nasution',
            'Natawijaya', 'Negara', 'Nugroho', 'Nurdin', 'Nurhadi', 'Nuryanto', 'Oktavianus', 'Pambudi', 'Panjaitan', 'Parapat',
            'Pardede', 'Pasaribu', 'Patria', 'Perkasa', 'Permadi', 'Pohan', 'Pramudya', 'Pranata', 'Prasetyo', 'Prayoga'
        ];

        $femaleFirstNames = [
            'Aqila', 'Khanza', 'Kayyisa', 'Alesha', 'Almira', 'Mikayla', 'Qiana', 'Shakila', 'Adzkia', 'Clarissa',
            'Davina', 'Freya', 'Ghina', 'Humaira', 'Inara', 'Jihan', 'Keyla', 'Livia', 'Maudy', 'Naura',
            'Olivia', 'Queenza', 'Raisya', 'Syakira', 'Talita', 'Valerie', 'Zalfa', 'Zahira', 'Adiva', 'Alika',
            'Amara', 'Anindya', 'Arsyila', 'Azalea', 'Calista', 'Chika', 'Danisha', 'Delisha', 'Eleanor', 'Fathiya',
            'Felicia', 'Gendis', 'Giselle', 'Hafsah', 'Hana', 'Izzati', 'Jasmine', 'Kania', 'Keira', 'Kinanti',
            'Kirana', 'Latisha', 'Lovina', 'Mahira', 'Marsha', 'Medina', 'Nadhira', 'Nafisah', 'Naira', 'Najwa',
            'Nayla', 'Nesya', 'Qaireen', 'Queenara', 'Rania', 'Rara', 'Renata', 'Sabina', 'Safa', 'Salma',
            'Samira', 'Savina', 'Sekar', 'Shafa', 'Shella', 'Sheryl', 'Syaquila', 'Tania', 'Tsabita', 'Vania',
            'Velove', 'Yumna', 'Zafira', 'Zaskia', 'Zia', 'Zivanna', 'Ayla', 'Callia', 'Elina', 'Fara',
            'Hilya', 'Kayla', 'Kiara', 'Luna', 'Meisya', 'Raisa', 'Nabila', 'Zahra', 'Syifa', 'Aurelia',
            'Keisha', 'Nadya', 'Aulia', 'Khairunnisa', 'Tiara', 'Alyssa', 'Dinda', 'Anisa', 'Salsabila', 'Cintya',
            'Intan', 'Firda', 'Shafira', 'Adinda', 'Mutia', 'Rahma', 'Safira', 'Aisyah', 'Tasya', 'Thalita'
        ];

        $femaleMiddleNames = [
            'Aulia', 'Zahra', 'Syifa', 'Nabila', 'Putri', 'Ayu', 'Intan', 'Cahya', 'Dinda', 'Anisa',
            'Tiara', 'Sekar', 'Rani', 'Maya', 'Firda', 'Shafira', 'Adinda', 'Mutia', 'Rahma', 'Safira',
            'Aisyah', 'Nurul', 'Dewi', 'Fitri', 'Indah', 'Wulan', 'Dian', 'Tari', 'Gita', 'Melati',
            'Citra', 'Bunga', 'Laras', 'Amanda', 'Audrey', 'Bianca', 'Carissa', 'Celine', 'Devina', 'Elena',
            'Felicia', 'Gisella', 'Hanna', 'Irene', 'Jessica', 'Karin', 'Kayla', 'Kirana', 'Laila', 'Marsha',
            'Michelle', 'Monica', 'Nadine', 'Naomi', 'Natasha', 'Olivia', 'Rachel', 'Raisa', 'Regina', 'Renata',
            'Sabrina', 'Sherina', 'Sonia', 'Tasya', 'Thalita', 'Vanessa', 'Vania', 'Widya', 'Yasmin', 'Zaskia',
            'Khanza', 'Alesha', 'Almira', 'Mikayla', 'Clarissa', 'Davina', 'Humaira', 'Inara', 'Naura', 'Rania'
        ];

        // 260 nama belakang perempuan unik (100% berbeda dengan daftar laki-laki, total 520 marga/nama belakang unik)
        $femaleLastNames = [
            'Azzahra', 'Salsabila', 'Maharani', 'Putri', 'Ramadhani', 'Kusumawardhani', 'Wijayanti', 'Permatasari', 'Auliani', 'Khairunnisa',
            'Nabilah', 'Safitri', 'Cahyani', 'Prameswari', 'Kinanti', 'Larasati', 'Kirana', 'Rahmawati', 'Oktaviani', 'Anggraini',
            'Wulandari', 'Kartika', 'Amalia', 'Pratiwi', 'Febrianti', 'Hapsari', 'Paramita', 'Damayanti', 'Puspitasari', 'Handayani',
            'Lestari', 'Utami', 'Maulidya', 'Syahputri', 'Fadilah', 'Natasya', 'Aprillia', 'Hasna', 'Putriani', 'Saraswati',
            'Widyaningsih', 'Nuraini', 'Fitriani', 'Melati', 'Dewi', 'Sekarwangi', 'Puspa', 'Andriani', 'Purnamasari', 'Indriani',
            'Adelia', 'Adinda', 'Adira', 'Adisty', 'Adriana', 'Afifah', 'Agustina', 'Aini', 'Aisyah', 'Ajeng',
            'Alawiyah', 'Alda', 'Alifah', 'Aliya', 'Almira', 'Alvina', 'Amalina', 'Amanda', 'Amelia', 'Ananda',
            'Anastasia', 'Andini', 'Anggita', 'Anindita', 'Anisa', 'Anita', 'Annisa', 'Aprilia', 'Ardelia', 'Ariani',
            'Arini', 'Arista', 'Arum', 'Aryanti', 'Asih', 'Asmara', 'Astuti', 'Athaya', 'Audrey', 'Aurelia',
            'Ayuningtyas', 'Azalia', 'Azizah', 'Beby', 'Bella', 'Belinda', 'Berliana', 'Bianca', 'Bintang', 'Brigita',
            'Cahyaningrum', 'Calista', 'Camila', 'Cantika', 'Carissa', 'Celine', 'Chairunnisa', 'Chantika', 'Chelsea', 'Clarissa',
            'Claudia', 'Cynthia', 'Dalilah', 'Danastri', 'Dania', 'Dara', 'Davina', 'Dea', 'Debora', 'Delia',
            'Delima', 'Desi', 'Deswita', 'Devina', 'Diah', 'Dian', 'Diana', 'Dina', 'Dinda', 'Dini',
            'Dita', 'Dwi', 'Dwiyanti', 'Eka', 'Ekawati', 'Elena', 'Elisa', 'Eliza', 'Elizabeth', 'Ella',
            'Ellena', 'Elma', 'Elsa', 'Elvira', 'Emilia', 'Endah', 'Endang', 'Erika', 'Erlina', 'Erna',
            'Ernawati', 'Esti', 'Eva', 'Evelyn', 'Fadhila', 'Fahira', 'Fajriah', 'Fanny', 'Farah', 'Farida',
            'Fatimah', 'Fauziah', 'Febriana', 'Felicia', 'Feni', 'Fika', 'Fina', 'Fiona', 'Firda', 'Fitria',
            'Fransiska', 'Freya', 'Gabriella', 'Galuh', 'Gendis', 'Ghina', 'Gina', 'Gisella', 'Gita', 'Grace',
            'Hafizah', 'Halimah', 'Hana', 'Hanifah', 'Hanna', 'Hardiyanti', 'Hariyanti', 'Hartati', 'Haryanti', 'Hasanah',
            'Hayati', 'Helga', 'Hilda', 'Humaira', 'Husna', 'Ida', 'Ika', 'Inayah', 'Indah', 'Indira',
            'Indrawati', 'Intan', 'Ira', 'Irene', 'Irma', 'Irna', 'Isabella', 'Isma', 'Isnawati', 'Istiqomah',
            'Ivana', 'Jasmine', 'Jelita', 'Jessica', 'Jihan', 'Julia', 'Juliana', 'Juniarti', 'Kamila', 'Kania',
            'Karina', 'Kartini', 'Kayla', 'Keisha', 'Kemala', 'Keyla', 'Khadijah', 'Khalisa', 'Khanza', 'Kinar',
            'Kurniawati', 'Kusumawati', 'Laila', 'Lailatul', 'Laras', 'Latifah', 'Laura', 'Lidya', 'Lilis', 'Lina',
            'Linda', 'Listiani', 'Livia', 'Lucia', 'Lulu', 'Luthfiyah', 'Maimunah', 'Maisarah', 'Malika', 'Mardiana',
            'Maria', 'Marlina', 'Marsha', 'Maulida', 'Maya', 'Meilani', 'Melani', 'Melinda', 'Mila', 'Monica'
        ];

        $instansiPusat = [
            'Kementerian Imigrasi dan Pemasyarakatan',
            'Kementerian Hukum',
            'Kementerian Hak Asasi Manusia',
            'Kementerian Keuangan',
            'Kementerian Pendidikan Dasar dan Menengah',
            'Kementerian Pendidikan Tinggi, Sains, dan Teknologi',
            'Kejaksaan Agung Republik Indonesia',
            'Mahkamah Agung Republik Indonesia',
            'Badan Intelijen Negara',
            'Kementerian Kesehatan',
            'Kementerian Agama',
            'Kementerian Pertahanan',
            'Kementerian Perhubungan',
            'Kementerian Komunikasi dan Digital',
            'Kementerian Dalam Negeri',
            'Kementerian Luar Negeri',
            'Kementerian Agraria dan Tata Ruang / BPN',
            'Kementerian Pekerjaan Umum',
            'Kementerian Pertanian',
            'Kementerian Sosial',
            'Kementerian Ketenagakerjaan',
            'Badan Pusat Statistik',
            'Badan Kepegawaian Negara',
            'Badan Pemeriksa Keuangan',
            'Komisi Pemberantasan Korupsi',
            'Badan Narkotika Nasional',
            'Otorita Ibu Kota Nusantara'
        ];

        $instansiDaerah = [
            'Pemerintah Provinsi DKI Jakarta',
            'Pemerintah Provinsi Jawa Barat',
            'Pemerintah Provinsi Jawa Tengah',
            'Pemerintah Provinsi Jawa Timur',
            'Pemerintah Provinsi Banten',
            'Pemerintah Provinsi DI Yogyakarta',
            'Pemerintah Provinsi Sumatera Selatan',
            'Pemerintah Provinsi Sumatera Utara',
            'Pemerintah Provinsi Sumatera Barat',
            'Pemerintah Provinsi Riau',
            'Pemerintah Provinsi Lampung',
            'Pemerintah Provinsi Bali',
            'Pemerintah Provinsi Kalimantan Timur',
            'Pemerintah Provinsi Sulawesi Selatan',
            'Pemerintah Kota Palembang',
            'Pemerintah Kota Surabaya',
            'Pemerintah Kota Bandung',
            'Pemerintah Kota Medan',
            'Pemerintah Kota Makassar',
            'Pemerintah Kabupaten Bogor'
        ];

        $provinsiList  = [
            '11', '12', '13', '14', '15', '16', '17', '18', '19', '21',
            '31', '32', '33', '34', '35', '36', '51', '52', '53',
            '61', '62', '63', '64', '65', '71', '72', '73', '74', '75', '76',
            '81', '82', '91', '92'
        ];
        $dummyPassword = bcrypt('dummy_bot_password');

        $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65;
        $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80;
        $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

        DB::transaction(function () use (
            $amount, $tryout,
            $maleFirstNames, $maleMiddleNames, $maleLastNames,
            $femaleFirstNames, $femaleMiddleNames, $femaleLastNames,
            $instansiPusat, $instansiDaerah, $provinsiList, $dummyPassword, $pgTwk, $pgTiu, $pgTkp
        ) {
            $maxQuestions = $tryout->questions_count > 0 ? $tryout->questions_count : 100;

            // Acak daftar nama belakang dan ambil satu per satu (pop) agar dijamin 100% tidak ada nama belakang kembar dalam 1 eksekusi
            $availableMaleLastNames   = array_values(array_unique($maleLastNames));
            $availableFemaleLastNames = array_values(array_unique($femaleLastNames));
            shuffle($availableMaleLastNames);
            shuffle($availableFemaleLastNames);

            $usedFullNames = [];

            for ($i = 0; $i < $amount; $i++) {
                $isMale = (bool) random_int(0, 1);

                // Jika stok nama belakang salah satu gender habis (misal batch mendekati 500), alihkan ke gender satunya
                if ($isMale && empty($availableMaleLastNames)) {
                    $isMale = false;
                } elseif (!$isMale && empty($availableFemaleLastNames)) {
                    $isMale = true;
                }

                $lastName = $isMale
                    ? array_pop($availableMaleLastNames)
                    : array_pop($availableFemaleLastNames);

                do {
                    $useThreeWords = (bool) random_int(0, 1);

                    if ($isMale) {
                        $firstName = $maleFirstNames[array_rand($maleFirstNames)];
                        if ($useThreeWords) {
                            $middleName = $maleMiddleNames[array_rand($maleMiddleNames)];
                            while ($middleName === $firstName || $middleName === $lastName) {
                                $middleName = $maleMiddleNames[array_rand($maleMiddleNames)];
                            }
                            $fullName = "{$firstName} {$middleName} {$lastName}";
                        } else {
                            $fullName = "{$firstName} {$lastName}";
                        }
                    } else {
                        $firstName = $femaleFirstNames[array_rand($femaleFirstNames)];
                        if ($useThreeWords) {
                            $middleName = $femaleMiddleNames[array_rand($femaleMiddleNames)];
                            while ($middleName === $firstName || $middleName === $lastName) {
                                $middleName = $femaleMiddleNames[array_rand($femaleMiddleNames)];
                            }
                            $fullName = "{$firstName} {$middleName} {$lastName}";
                        } else {
                            $fullName = "{$firstName} {$lastName}";
                        }
                    }
                } while (isset($usedFullNames[$fullName]));

                $usedFullNames[$fullName] = true;

                $isPusat = random_int(1, 100) <= 75;
                $assignedInstansi = $isPusat
                    ? $instansiPusat[array_rand($instansiPusat)]
                    : $instansiDaerah[array_rand($instansiDaerah)];

                $user = User::create([
                    'name'              => $fullName,
                    'email'             => 'bot_' . Str::random(8) . '@cpnsnusantara.dummy',
                    'password'          => $dummyPassword,
                    'agency_name'       => $assignedInstansi,
                    'province_code'     => $provinsiList[array_rand($provinsiList)],
                    'email_verified_at' => now(),
                ]);

                if ($tryout->category === 'skb') {
                    $twk = 0;
                    $tiu = 0;
                    $tkp = 0;

                    $minCorrect   = max(10, (int) floor($maxQuestions * 0.30));
                    $maxCorrect   = max($minCorrect + 5, (int) floor($maxQuestions * 0.90));
                    $correctCount = random_int($minCorrect, $maxCorrect);

                    $total    = $correctCount * 5;
                    $isPassed = true;
                } else {
                    $twk      = random_int(10, 27) * 5;
                    $tiu      = random_int(12, 31) * 5;
                    $tkp      = random_int(130, 210);
                    $total    = $twk + $tiu + $tkp;
                    $isPassed = ($twk >= $pgTwk && $tiu >= $pgTiu && $tkp >= $pgTkp);
                }

                ExamAttempt::create([
                    'user_id'      => $user->id,
                    'tryout_id'    => $tryout->id,
                    'twk_score'    => $twk,
                    'tiu_score'    => $tiu,
                    'tkp_score'    => $tkp,
                    'total_score'  => $total,
                    'is_passed'    => $isPassed,
                    'answers'      => [],
                    'completed_at' => now()->subMinutes(random_int(1, 10000)),
                ]);
            }
        });

        return back()->with('success', "Berhasil menambahkan {$amount} peserta fiktif ke Tryout ini!");
    }

    public function results(Request $request, Tryout $tryout)
    {
        $search = $request->input('search');

        $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65;
        $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80;
        $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

        $bestAttemptIds = ExamAttempt::where('tryout_id', $tryout->id)
            ->whereNotNull('completed_at')
            ->when($search, function ($query) use ($search) {
                $query->whereHas('user', function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            })
            ->get()
            ->groupBy('user_id')
            ->map(function ($userAttempts) use ($tryout, $pgTwk, $pgTiu, $pgTkp) {
                return $userAttempts->sortByDesc(function ($a) use ($tryout, $pgTwk, $pgTiu, $pgTkp) {
                    if ($tryout->category === 'skb') {
                        $isPassed = 1;
                        return sprintf('%d-%05d', $isPassed, $a->total_score);
                    } else {
                        $isPassed = ($a->twk_score >= $pgTwk && $a->tiu_score >= $pgTiu && $a->tkp_score >= $pgTkp) ? 1 : 0;
                        return sprintf('%d-%03d-%03d-%03d-%03d', $isPassed, $a->total_score, $a->tkp_score, $a->tiu_score, $a->twk_score);
                    }
                })->first()->id;
            })
            ->values();

        $attemptsPaginated = ExamAttempt::with('user')
            ->whereIn('id', $bestAttemptIds)
            ->get()
            ->sortByDesc(function ($a) use ($tryout, $pgTwk, $pgTiu, $pgTkp) {
                if ($tryout->category === 'skb') {
                    $isPassed = 1;
                    return sprintf('%d-%05d', $isPassed, $a->total_score);
                } else {
                    $isPassed = ($a->twk_score >= $pgTwk && $a->tiu_score >= $pgTiu && $a->tkp_score >= $pgTkp) ? 1 : 0;
                    return sprintf('%d-%03d-%03d-%03d-%03d', $isPassed, $a->total_score, $a->tkp_score, $a->tiu_score, $a->twk_score);
                }
            })
            ->values();

        $currentPage  = LengthAwarePaginator::resolveCurrentPage();
        $perPage      = 10;
        $currentItems = $attemptsPaginated->slice(($currentPage - 1) * $perPage, $perPage)->values();

        $results = new LengthAwarePaginator(
            $currentItems,
            $attemptsPaginated->count(),
            $perPage,
            $currentPage,
            [
                'path'  => '/' . ltrim($request->path(), '/'),
                'query' => $request->query(),
            ]
        );

        $results->getCollection()->transform(function ($a, $key) use ($currentPage, $perPage, $tryout, $pgTwk, $pgTiu, $pgTkp) {
            if ($tryout->category === 'skb') {
                $isPassed = true;
            } else {
                $isPassed = ($a->twk_score >= $pgTwk && $a->tiu_score >= $pgTiu && $a->tkp_score >= $pgTkp);
            }

            return [
                'id'           => $a->id,
                'rank'         => (($currentPage - 1) * $perPage) + $key + 1,
                'user_name'    => $a->user->name ?? 'User Telah Dihapus',
                'user_email'   => $a->user->email ?? '-',
                'twk_score'    => $a->twk_score,
                'tiu_score'    => $a->tiu_score,
                'tkp_score'    => $a->tkp_score,
                'total_score'  => $a->total_score,
                'is_passed'    => $isPassed,
                'completed_at' => $a->completed_at ? Carbon::parse($a->completed_at)->format('d M Y H:i') : '-',
            ];
        });

        return Inertia::render('Admin/Tryout/Results', [
            'tryout'  => $tryout,
            'results' => $results,
            'filters' => $request->only(['search'])
        ]);
    }

    public function destroyAttempt(ExamAttempt $attempt)
    {
        $attempt->delete();
        return back()->with('success', 'Data pengerjaan peserta berhasil dihapus. Peserta sekarang dapat mengikuti ujian kembali.');
    }

    public function recalculate(Tryout $tryout)
    {
        $questions = Question::where('tryout_id', $tryout->id)->get()->keyBy('id');
        $attempts  = ExamAttempt::where('tryout_id', $tryout->id)
                        ->whereNotNull('completed_at')
                        ->get();

        $updatedCount = 0;

        $pgTwk = ExamAttempt::PASSING_GRADE_TWK ?? 65;
        $pgTiu = ExamAttempt::PASSING_GRADE_TIU ?? 80;
        $pgTkp = ExamAttempt::PASSING_GRADE_TKP ?? 166;

        foreach ($attempts as $attempt) {
            $twkScore = 0;
            $tiuScore = 0;
            $tkpScore = 0;
            $skbScore = 0;

            $userAnswers = $attempt->answers;
            if (is_string($userAnswers)) {
                $userAnswers = json_decode($userAnswers, true);
            }

            if (is_array($userAnswers) || is_object($userAnswers)) {
                foreach ($userAnswers as $key => $answerData) {
                    $questionId = (is_array($answerData) && isset($answerData['question_id']))
                        ? $answerData['question_id']
                        : $key;

                    $userChoiceRaw = (is_array($answerData) && isset($answerData['answer']))
                        ? $answerData['answer']
                        : (is_scalar($answerData) ? (string) $answerData : null);

                    $userChoice = $userChoiceRaw !== null ? strtoupper(trim($userChoiceRaw)) : null;

                    if (isset($questions[$questionId]) && $userChoice !== null && $userChoice !== '') {
                        $question = $questions[$questionId];
                        $category = strtoupper(trim($question->category ?? $question->type ?? $question->kategori ?? ''));

                        if ($tryout->category === 'skb') {
                            $correctAnswer = strtoupper(trim((string) $question->correct_answer));
                            if ($userChoice === $correctAnswer) {
                                $skbScore += 5;
                            }
                        } elseif ($category === 'TWK' || $category === 'TIU') {
                            $correctAnswer = strtoupper(trim((string) $question->correct_answer));
                            if ($userChoice === $correctAnswer) {
                                if ($category === 'TWK') $twkScore += 5;
                                if ($category === 'TIU') $tiuScore += 5;
                            }
                        } elseif ($category === 'TKP') {
                            $foundScore = false;

                            if (!empty($question->tkp_scores)) {
                                $tkpScoresMap = is_string($question->tkp_scores) ? json_decode($question->tkp_scores, true) : $question->tkp_scores;
                                if (is_array($tkpScoresMap)) {
                                    if (isset($tkpScoresMap[$userChoice])) {
                                        $tkpScore += (int) $tkpScoresMap[$userChoice];
                                        $foundScore = true;
                                    } elseif (isset($tkpScoresMap[strtolower($userChoice)])) {
                                        $tkpScore += (int) $tkpScoresMap[strtolower($userChoice)];
                                        $foundScore = true;
                                    }
                                }
                            }

                            if (!$foundScore && !empty($question->points)) {
                                $pointsMap = is_string($question->points) ? json_decode($question->points, true) : $question->points;
                                if (is_array($pointsMap)) {
                                    if (isset($pointsMap[$userChoice])) {
                                        $tkpScore += (int) $pointsMap[$userChoice];
                                        $foundScore = true;
                                    } elseif (isset($pointsMap[strtolower($userChoice)])) {
                                        $tkpScore += (int) $pointsMap[strtolower($userChoice)];
                                        $foundScore = true;
                                    }
                                }
                            }

                            if (!$foundScore) {
                                $possibleColumns = [
                                    'point_' . strtolower($userChoice),
                                    'poin_' . strtolower($userChoice),
                                    'score_' . strtolower($userChoice),
                                    'skor_' . strtolower($userChoice),
                                    strtolower($userChoice),
                                ];

                                foreach ($possibleColumns as $col) {
                                    if (isset($question->$col)) {
                                        $tkpScore += (int) $question->$col;
                                        break;
                                    }
                                }
                            }
                        }
                    }
                }
            }

            if ($tryout->category === 'skb') {
                $attempt->twk_score   = 0;
                $attempt->tiu_score   = 0;
                $attempt->tkp_score   = 0;
                $attempt->total_score = $skbScore;
                $attempt->is_passed   = true;
            } else {
                $attempt->twk_score   = $twkScore;
                $attempt->tiu_score   = $tiuScore;
                $attempt->tkp_score   = $tkpScore;
                $attempt->total_score = $twkScore + $tiuScore + $tkpScore;
                $attempt->is_passed   = ($twkScore >= $pgTwk && $tiuScore >= $pgTiu && $tkpScore >= $pgTkp);
            }

            $attempt->save();
            $updatedCount++;
        }

        return back()->with('success', "Kalkulasi berhasil! {$updatedCount} data peserta telah diperbarui.");
    }
}