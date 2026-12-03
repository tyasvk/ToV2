<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\Tryout;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class QuestionManagerController extends Controller
{
    public function index(Tryout $tryout)
    {
        $questions = $tryout->questions()
            ->orderBy('order', 'asc')
            ->orderBy('id', 'asc')
            ->get();
        
        return Inertia::render('Admin/Question/Index', [
            'tryout'    => $tryout,
            'questions' => $questions
        ]);
    }

    /**
     * Upload gambar inline untuk rich text editor pada kolom pertanyaan.
     */
    public function uploadImage(Request $request)
    {
        $request->validate([
            'image' => ['required', 'file', 'mimes:jpeg,png,jpg,gif,webp', 'max:10240'], // Maks 10MB
        ]);

        $path = $request->file('image')->store('questions/inline', 'public');

        return response()->json([
            'url' => '/storage/' . $path,
        ]);
    }

    public function store(Request $request, Tryout $tryout)
    {
        $rules = [
            'content'         => 'nullable|string',
            'image'           => 'nullable|image|max:5120',
            'options'         => 'required|array',
            'options.*'       => 'nullable|string',
            'option_images.*' => 'nullable|image|max:5120', 
            'explanation'     => 'nullable|string',
            'sub_category'    => 'nullable|string',
        ];

        // Validasi dinamis SKB vs SKD
        if ($tryout->category === 'skb') {
            $rules['correct_answer'] = 'required|string';
        } else {
            $rules['type'] = 'required|in:TWK,TIU,TKP';
            if ($request->type === 'TKP') {
                $rules['tkp_scores'] = 'required|array';
            } else {
                $rules['correct_answer'] = 'required|string';
            }
        }

        $request->validate($rules);

        $data = $request->except(['option_images', 'existing_option_images', 'remove_image']);
        $data['content'] = $request->content ?? '';

        // Otomatis assign type SKB jika kategori adalah skb
        if ($tryout->category === 'skb') {
            $data['type'] = 'SKB';
            $data['tkp_scores'] = null;
        } elseif ($request->type === 'TKP') {
            $data['correct_answer'] = null;
        }

        $options = $request->options ?? [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $opt) {
            $options[$opt] = isset($options[$opt]) ? $options[$opt] : '';
        }
        $data['options'] = $options;

        if ($request->hasFile('image')) {
            $data['image'] = $request->file('image')->store('questions', 'public');
        }

        if ($request->hasFile('option_images')) {
            $optionImagePaths = [];
            foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
                if ($request->hasFile("option_images.{$key}")) {
                    $optionImagePaths[$key] = $request->file("option_images.{$key}")->store('option_images', 'public');
                }
            }
            $data['option_images'] = $optionImagePaths;
        }

        $maxOrder = $tryout->questions()->max('order') ?? 0;
        $data['order'] = $maxOrder + 1;

        $tryout->questions()->create($data);

        return back()->with('message', 'Soal berhasil disimpan!');
    }

    public function update(Request $request, Tryout $tryout, Question $question)
    {
        $rules = [
            'content'         => 'nullable|string',
            'image'           => 'nullable|image|max:5120',
            'remove_image'    => 'nullable|boolean',
            'options'         => 'required|array',
            'options.*'       => 'nullable|string', 
            'option_images.*' => 'nullable|image|max:5120',
            'explanation'     => 'nullable|string',
            'sub_category'    => 'nullable|string',
        ];

        // Validasi dinamis SKB vs SKD
        if ($tryout->category === 'skb') {
            $rules['correct_answer'] = 'required|string';
        } else {
            $rules['type'] = 'required|in:TWK,TIU,TKP';
            if ($request->type === 'TKP') {
                $rules['tkp_scores'] = 'required|array';
            } else {
                $rules['correct_answer'] = 'required|string';
            }
        }

        $request->validate($rules);

        $data = $request->except(['option_images', 'existing_option_images', 'remove_image']);
        $data['content'] = $request->content ?? '';

        // Otomatis assign type SKB jika kategori adalah skb
        if ($tryout->category === 'skb') {
            $data['type'] = 'SKB';
            $data['tkp_scores'] = null;
        } elseif ($request->type === 'TKP') {
            $data['correct_answer'] = null;
        }

        $options = $request->options ?? [];
        foreach (['a', 'b', 'c', 'd', 'e'] as $opt) {
            $options[$opt] = isset($options[$opt]) ? $options[$opt] : '';
        }
        $data['options'] = $options;

        // Kelola ganti atau hapus Gambar Header Soal
        if ($request->hasFile('image')) {
            if ($question->image && Storage::disk('public')->exists($question->image)) {
                Storage::disk('public')->delete($question->image);
            }
            $data['image'] = $request->file('image')->store('questions', 'public');
        } elseif ($request->boolean('remove_image')) {
            if ($question->image && Storage::disk('public')->exists($question->image)) {
                Storage::disk('public')->delete($question->image);
            }
            $data['image'] = null;
        } else {
            unset($data['image']);
        }

        $optionImagePaths = is_string($question->option_images) ? json_decode($question->option_images, true) : ($question->option_images ?? []);

        foreach (['a', 'b', 'c', 'd', 'e'] as $key) {
            if ($request->hasFile("option_images.{$key}")) {
                if (!empty($optionImagePaths[$key]) && Storage::disk('public')->exists($optionImagePaths[$key])) {
                    Storage::disk('public')->delete($optionImagePaths[$key]);
                }
                $optionImagePaths[$key] = $request->file("option_images.{$key}")->store('option_images', 'public');
            }
        }
        $data['option_images'] = $optionImagePaths;

        $question->update($data);

        return back()->with('message', 'Soal berhasil diperbarui!');
    }

    public function destroy(Tryout $tryout, Question $question)
    {
        if ($question->image && Storage::disk('public')->exists($question->image)) {
            Storage::disk('public')->delete($question->image);
        }

        $optionImages = is_string($question->option_images) ? json_decode($question->option_images, true) : ($question->option_images ?? []);
        if (is_array($optionImages)) {
            foreach ($optionImages as $imgPath) {
                if (!empty($imgPath) && Storage::disk('public')->exists($imgPath)) {
                    Storage::disk('public')->delete($imgPath);
                }
            }
        }

        $question->delete();
        return back()->with('message', 'Soal berhasil dihapus.');
    }

    public function bulkDestroy(Request $request, Tryout $tryout)
    {
        $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:questions,id',
        ]);

        $questions = Question::where('tryout_id', $tryout->id)
            ->whereIn('id', $request->ids)
            ->get();

        if ($questions->isEmpty()) {
            return back()->with('message', 'Tidak ada soal yang dipilih.');
        }

        $deletedCount = $questions->count();

        DB::transaction(function () use ($questions, $tryout) {
            foreach ($questions as $question) {
                if ($question->image && Storage::disk('public')->exists($question->image)) {
                    Storage::disk('public')->delete($question->image);
                }

                $optionImages = is_string($question->option_images)
                    ? json_decode($question->option_images, true)
                    : ($question->option_images ?? []);

                if (is_array($optionImages)) {
                    foreach ($optionImages as $imgPath) {
                        if (!empty($imgPath) && Storage::disk('public')->exists($imgPath)) {
                            Storage::disk('public')->delete($imgPath);
                        }
                    }
                }

                $question->delete();
            }

            // Rapikan kembali urutan nomor soal yang tersisa
            $remainingIds = $tryout->questions()
                ->orderBy('order', 'asc')
                ->orderBy('id', 'asc')
                ->pluck('id');

            foreach ($remainingIds as $index => $id) {
                Question::where('id', $id)->update(['order' => $index + 1]);
            }
        });

        return back()->with('message', "{$deletedCount} soal berhasil dihapus.");
    }

    public function reorder(Request $request)
    {
        $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:questions,id',
        ]);

        DB::transaction(function () use ($request) {
            foreach ($request->ids as $index => $id) {
                Question::where('id', $id)->update(['order' => $index + 1]);
            }
        });

        return back()->with('message', 'Urutan soal diperbarui');
    }

    public function import(Request $request, Tryout $tryout)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt|max:2048',
        ]);

        $file = $request->file('file');
        $path = $file->getRealPath();

        $handle = fopen($path, "r");
        $firstLine = fgets($handle);
        $delimiter = (strpos($firstLine, ';') !== false) ? ';' : ',';
        rewind($handle);

        fgetcsv($handle, 0, $delimiter); // Lewati header

        DB::beginTransaction();
        try {
            $count = 0;
            $maxOrder = $tryout->questions()->max('order') ?? 0;

            while (($row = fgetcsv($handle, 0, $delimiter)) !== FALSE) {
                if (empty($row[0]) || empty($row[1])) continue;

                $type = strtoupper(trim($row[0]));
                
                // Jika tryout SKB, paksakan tipe soal menjadi SKB (Abaikan isi CSV)
                if ($tryout->category === 'skb') {
                    $type = 'SKB';
                }
                
                $options = [
                    'a' => $row[2] ?? '',
                    'b' => $row[3] ?? '',
                    'c' => $row[4] ?? '',
                    'd' => $row[5] ?? '',
                    'e' => $row[6] ?? '',
                ];

                $correctAnswer = trim($row[7] ?? '');
                $tkpScores = null;

                if ($type === 'TKP' && strlen($correctAnswer) === 5) {
                    $tkpScores = [
                        'a' => (int)$correctAnswer[0],
                        'b' => (int)$correctAnswer[1],
                        'c' => (int)$correctAnswer[2],
                        'd' => (int)$correctAnswer[3],
                        'e' => (int)$correctAnswer[4],
                    ];
                    $correctAnswer = null;
                }

                $maxOrder++;

                $tryout->questions()->create([
                    'type'           => $type,
                    'content'        => $row[1],
                    'options'        => $options,
                    'correct_answer' => $correctAnswer,
                    'tkp_scores'     => $tkpScores,
                    'explanation'    => $row[8] ?? '',
                    'sub_category'   => $row[9] ?? null, 
                    'order'          => $maxOrder
                ]);
                $count++;
            }

            DB::commit();
            fclose($handle);
            return back()->with('message', "Berhasil mengimpor $count soal!");

        } catch (\Exception $e) {
            DB::rollBack();
            fclose($handle);
            return back()->withErrors(['file' => 'Gagal membaca isi file: ' . $e->getMessage()]);
        }
    }
}