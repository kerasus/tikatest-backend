<?php

namespace App\Services;

use App\Models\Exam;
use App\Models\User;
use Hekmatinasser\Verta\Verta;
use Illuminate\Support\Str;
use App\Models\AcademicTerm;
use Illuminate\Http\Request;
use App\Models\TermEnrollment;
use Illuminate\Support\Carbon;
use App\Models\OnlineExamDetail;
use Illuminate\Http\UploadedFile;
use App\Models\OnlineExamBooklet;
use App\Models\OnlineExamSession;
use App\Models\InPersonExamResult;
use App\Models\InPersonExamDetail;
use App\Models\OnlineExamAnswerKey;
use App\Models\ExamCategoryTermLimit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use App\Services\Notification\NotificationMessage;
use App\Services\Notification\NotificationManager;

class ExamService
{
    public function __construct(
        protected FileStorageService $fileStorageService,
        protected NotificationManager $notificationManager
    ) {}

    public function createOnlineExam(array $validated, Request $request): Exam
    {
        $termId = $validated['term_id'] ?? null;
        $this->enforceOnlineLessonExclusivity($validated);
        $exam = Exam::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'lesson_id' => $validated['lesson_id'],
            'min_passing_score' => $validated['min_passing_score'] ?? null,
            'max_score' => $validated['max_score'] ?? null,
            'delivery_mode' => 'online',
            'exam_category_id' => $validated['exam_category_id'],
            'term_id' => $termId,
            'created_by' => $validated['created_by'] ?? $request->user()->id,
        ]);

        $exam->occurrence = $validated['occurrence'] ?? $this->enforceTermOccurrence(
            $exam->id,
            $validated['exam_category_id'],
            $termId
        );
        $exam->save();

        $onlineDetail = OnlineExamDetail::create([
            'exam_id' => $exam->id,
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'time_limit_minutes' => $validated['time_limit_minutes'] ?? null,
            'visible_at' => $validated['visible_at'] ?? null,
            'answers_visible_at' => $validated['answers_visible_at'] ?? null,
            'content' => $this->processExamContent($request, 'content'),
            'solution' => $this->processExamContent($request, 'solution'),
            'show_content_to_absentees_after_end' => $validated['show_content_to_absentees_after_end'] ?? true,
            'show_solution_to_absentees_after_end' => $validated['show_solution_to_absentees_after_end'] ?? true,
            'show_answer_key_to_absentees_after_end' => $validated['show_answer_key_to_absentees_after_end'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        if (! empty($validated['booklets'])) {
            $this->createBooklets($onlineDetail, $validated['booklets'], ! empty($validated['lesson_id']));
        }

        if (! empty($validated['answer_keys'])) {
            $this->createAnswerKeys($exam, $validated['answer_keys']);
        }

        if (! empty($validated['class_ids'])) {
            $exam->classes()->sync($validated['class_ids'], false);
        }

        if (! empty($validated['academic_level_ids'])) {
            $exam->academicLevels()->sync($validated['academic_level_ids'], false);
        }

        return $exam;
    }

    public function updateOnlineExam(Exam $exam, array $validated, Request $request): Exam
    {
        $this->enforceOnlineLessonExclusivity($validated);
        $exam->update([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'lesson_id' => $validated['lesson_id'] ?? null,
            'min_passing_score' => $validated['min_passing_score'] ?? null,
            'max_score' => $validated['max_score'] ?? null,
            'delivery_mode' => 'online',
            'exam_category_id' => $validated['exam_category_id'],
            'created_by' => $validated['created_by'] ?? $request->user()->id,
        ]);

        $exam->term_id = $validated['term_id'] ?? $exam->term_id;
        if (array_key_exists('occurrence', $validated) && $validated['occurrence'] !== null) {
            $exam->occurrence = $validated['occurrence'];
        } elseif ($validated['term_id'] ?? null) {
            $exam->occurrence = $this->enforceTermOccurrence(
                $exam->id,
                $exam->exam_category_id,
                $validated['term_id']
            );
        }
        $exam->save();

        $existingDetail = OnlineExamDetail::where('exam_id', $exam->id)->first();
        $updateData = [
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'],
            'time_limit_minutes' => $validated['time_limit_minutes'] ?? null,
            'visible_at' => $validated['visible_at'] ?? null,
            'answers_visible_at' => $validated['answers_visible_at'] ?? null,
            'show_content_to_absentees_after_end' => $validated['show_content_to_absentees_after_end'] ?? true,
            'show_solution_to_absentees_after_end' => $validated['show_solution_to_absentees_after_end'] ?? true,
            'show_answer_key_to_absentees_after_end' => $validated['show_answer_key_to_absentees_after_end'] ?? true,
            'created_by' => $request->user()->id,
        ];

        // استخراج ایمن مسیرهای قدیمی (حتی اگر cast نشده باشند و به صورت string/json باشند)
        $oldContent = $existingDetail?->content;
        if (is_string($oldContent)) {
            $oldContent = json_decode($oldContent, true);
        }
        $oldContentPath = is_array($oldContent) ? ($oldContent['path'] ?? null) : null;

        $oldSolution = $existingDetail?->solution;
        if (is_string($oldSolution)) {
            $oldSolution = json_decode($oldSolution, true);
        }
        $oldSolutionPath = is_array($oldSolution) ? ($oldSolution['path'] ?? null) : null;

        $mustDeleteOldContentFile = false;
        $mustDeleteOldSolutionFile = false;

        // پردازش Content
        if ($request->has('content') || $request->hasFile('content_file')) {
            $content = $this->processExamContent($request, 'content');
            $content = is_array($content) ? $content : [];

            // اگر فایل جدیدی نیامده ولی مسیر قبلی وجود داشته، مسیر را حفظ می‌کنیم
            if (! $request->hasFile('content_file') && $oldContentPath && ! isset($content['path']) && ! empty($content)) {
                $content['path'] = $oldContentPath;
            }

            $updateData['content'] = ! empty($content) ? $content : null;

            // شرط حذف: آپلود فایل جدید، یا خالی شدن کادر در صورتی که قبلاً فایلی بوده
            if ($oldContentPath && ($request->hasFile('content_file') || empty($content['path']))) {
                $mustDeleteOldContentFile = true;
            }
        }

        // پردازش Solution
        if ($request->has('solution') || $request->hasFile('solution_file')) {
            $solution = $this->processExamContent($request, 'solution');
            $solution = is_array($solution) ? $solution : [];

            // اگر فایل جدیدی نیامده ولی مسیر قبلی وجود داشته، مسیر را حفظ می‌کنیم
            if (! $request->hasFile('solution_file') && $oldSolutionPath && ! isset($solution['path']) && ! empty($solution)) {
                $solution['path'] = $oldSolutionPath;
            }

            $updateData['solution'] = ! empty($solution) ? $solution : null;

            // شرط حذف: آپلود فایل جدید، یا خالی شدن کادر در صورتی که قبلاً فایلی بوده
            if ($oldSolutionPath && ($request->hasFile('solution_file') || empty($solution['path']))) {
                $mustDeleteOldSolutionFile = true;
            }
        }

        $onlineDetail = OnlineExamDetail::updateOrCreate(
            ['exam_id' => $exam->id],
            $updateData
        );

        if (isset($validated['booklets'])) {
            $onlineDetail->booklets()->delete();
            $this->createBooklets($onlineDetail, $validated['booklets'], ! empty($validated['lesson_id']));
        }

        if (isset($validated['answer_keys'])) {
            OnlineExamAnswerKey::where('exam_id', $exam->id)->delete();
            $this->createAnswerKeys($exam, $validated['answer_keys']);
        }

        if (! empty($validated['class_ids'])) {
            $exam->classes()->sync($validated['class_ids']);
        }

        if (! empty($validated['academic_level_ids'])) {
            $exam->academicLevels()->sync($validated['academic_level_ids']);
        }

        // پاک‌سازی تمیز فایل‌های قبلی با FileStorageService
        if ($mustDeleteOldContentFile && $oldContentPath) {
            $this->fileStorageService->deletePublicFile($oldContentPath);
        }

        if ($mustDeleteOldSolutionFile && $oldSolutionPath) {
            $this->fileStorageService->deletePublicFile($oldSolutionPath);
        }

        return $exam;
    }

    public function createInPersonExam(array $validated, Request $request): Exam
    {
        $termId = $validated['term_id'] ?? null;
        $exam = Exam::create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'lesson_id' => $validated['lesson_id'],
            'min_passing_score' => $validated['min_passing_score'] ?? null,
            'max_score' => $validated['max_score'] ?? null,
            'delivery_mode' => 'in_person',
            'exam_category_id' => $validated['exam_category_id'],
            'term_id' => $termId,
            'created_by' => $validated['created_by'] ?? $request->user()->id,
        ]);

        $exam->occurrence = $validated['occurrence'] ?? $this->enforceTermOccurrence(
            $exam->id,
            $validated['exam_category_id'],
            $termId
        );
        $exam->save();

        $detail = InPersonExamDetail::create([
            'exam_id' => $exam->id,
            'held_at' => $validated['held_at'],
            'is_descriptive' => $validated['is_descriptive'] ?? false,
            'results_visible_at' => $validated['results_visible_at'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        if (! empty($validated['results'])) {
            foreach ($validated['results'] as $result) {
                InPersonExamResult::create([
                    'in_person_exam_id' => $detail->id,
                    'user_id' => $result['user_id'],
                    'raw_score' => $result['raw_score'] ?? null,
                    'scaled_score' => $result['scaled_score'] ?? null,
                    'recorded_by' => $request->user()->id,
                    't_score' => $result['t_score'] ?? null,
                ]);
            }
        }

        if ($request->filled('class_ids')) {
            $exam->classes()->sync($request->class_ids, false);
        }

        if ($request->filled('academic_level_ids')) {
            $exam->academicLevels()->sync($request->academic_level_ids, false);
        }

        return $exam;
    }

    public function updateExam(Exam $exam, array $validated, Request $request): Exam
    {
        $exam->update($validated);

        if ($request->filled('term_id')) {
            $exam->term_id = $request->input('term_id');
        } elseif ($validated['term_id'] ?? null) {
            $exam->term_id = $validated['term_id'];
        }

        if (array_key_exists('occurrence', $validated) && $validated['occurrence'] !== null) {
            $exam->occurrence = $validated['occurrence'];
        } elseif ($exam->term_id) {
            $exam->occurrence = $this->enforceTermOccurrence(
                $exam->id,
                $exam->exam_category_id,
                $exam->term_id
            );
        }
        $exam->save();

        $this->updateDetail($exam, $request);

        if ($request->has('class_ids')) {
            $classIds = $this->normalizeIds($request->input('class_ids'));
            $exam->classes()->sync($classIds);
        }

        if ($request->has('academic_level_ids')) {
            $academicLevelIds = $this->normalizeIds($request->input('academic_level_ids'));
            $exam->academicLevels()->sync($academicLevelIds);
        }

        return $exam;
    }

    /**
     * تبدیل ورودی‌های تکی، آرایه‌ای یا رشته‌های JSON به آرایه‌ای تمیز از شناسه‌های عددی
     */
    private function normalizeIds(mixed $ids): array
    {
        if (is_null($ids) || $ids === '') {
            return [];
        }

        if (is_string($ids)) {
            $decoded = json_decode($ids, true);
            $ids = is_array($decoded) ? $decoded : explode(',', $ids);
        }

        return collect((array) $ids)
            ->map(fn ($id) => is_numeric($id) ? (int) $id : null)
            ->filter(fn ($id) => ! is_null($id))
            ->values()
            ->all();
    }

    private function updateDetail(Exam $exam, Request $request): void
    {
        if ($exam->isInPerson()) {
            InPersonExamDetail::updateOrCreate(
                ['exam_id' => $exam->id],
                [
                    'held_at' => $request->input('held_at'),
                    'is_descriptive' => $request->boolean('is_descriptive', false),
                    'results_visible_at' => $request->input('results_visible_at'),
                    'created_by' => $request->user()->id,
                ]
            );

            return;
        }

        if (! $exam->isOnline()) {
            return;
        }

        $existingDetail = OnlineExamDetail::where('exam_id', $exam->id)->first();
        $updateData = [
            'starts_at' => $request->input('starts_at'),
            'ends_at' => $request->input('ends_at'),
            'time_limit_minutes' => $request->input('time_limit_minutes'),
            'visible_at' => $request->input('visible_at'),
            'answers_visible_at' => $request->input('answers_visible_at'),
            'show_content_to_absentees_after_end' => $request->boolean('show_content_to_absentees_after_end', true),
            'show_solution_to_absentees_after_end' => $request->boolean('show_solution_to_absentees_after_end', true),
            'show_answer_key_to_absentees_after_end' => $request->boolean('show_answer_key_to_absentees_after_end', true),
            'created_by' => $request->user()->id,
        ];
        $oldContentPath = null;
        $oldSolutionPath = null;
        $mustDeleteOldContentFile = false;
        $mustDeleteOldSolutionFile = false;

        if ($request->has('content') || $request->hasFile('content_file')) {
            $oldContent = $existingDetail?->content;
            $oldContentPath = is_array($oldContent) ? ($oldContent['path'] ?? null) : null;
            $newContent = $this->processExamContent($request, 'content');
            $newContent = is_array($newContent) ? $newContent : [];

            if (! $request->hasFile('content_file') && $oldContentPath) {
                $newContent['path'] = $oldContentPath;
            }

            $updateData['content'] = ! empty($newContent) ? $newContent : null;
            $mustDeleteOldContentFile = $request->hasFile('content_file') && $oldContentPath;
        }

        if ($request->has('solution') || $request->hasFile('solution_file')) {
            $oldSolution = $existingDetail?->solution;
            $oldSolutionPath = is_array($oldSolution) ? ($oldSolution['path'] ?? null) : null;
            $newSolution = $this->processExamContent($request, 'solution');
            $newSolution = is_array($newSolution) ? $newSolution : [];

            if (! $request->hasFile('solution_file') && $oldSolutionPath) {
                $newSolution['path'] = $oldSolutionPath;
            }

            $updateData['solution'] = ! empty($newSolution) ? $newSolution : null;
            $mustDeleteOldSolutionFile = $request->hasFile('solution_file') && $oldSolutionPath;
        }

        OnlineExamDetail::updateOrCreate(
            ['exam_id' => $exam->id],
            $updateData
        );

        if ($mustDeleteOldContentFile && $oldContentPath) {
            $this->fileStorageService->deletePublicFile($oldContentPath);
        }

        if ($mustDeleteOldSolutionFile && $oldSolutionPath) {
            $this->fileStorageService->deletePublicFile($oldSolutionPath);
        }
    }

    private function createBooklets(OnlineExamDetail $onlineDetail, array $booklets, bool $examHasLesson): void
    {
        foreach ($booklets as $booklet) {
            OnlineExamBooklet::create([
                'online_exam_id' => $onlineDetail->id,
                'lesson_id' => $examHasLesson ? null : ($booklet['lesson_id'] ?? null),
                'title' => $booklet['title'],
                'from_question' => $booklet['from_question'] ?? null,
                'to_question' => $booklet['to_question'] ?? null,
                'booklet_scores' => $booklet['booklet_scores'] ?? null,
            ]);
        }
    }

    private function createAnswerKeys(Exam $exam, array $answerKeys): void
    {
        foreach ($answerKeys as $answerKey) {
            OnlineExamAnswerKey::create([
                'exam_id' => $exam->id,
                'question_number' => $answerKey['question_number'],
                'number_of_choices' => $answerKey['number_of_choices'] ?? 4,
                'correct_option' => $answerKey['correct_option'],
                'weight' => ($answerKey['weight'] ?? '') === '' ? 1.0 : $answerKey['weight'],
                'has_negative_mark' => $answerKey['has_negative_mark'] ?? false,
                'is_active' => $answerKey['is_active'] ?? true,
            ]);
        }
    }

    private function enforceTermOccurrence(int $examId, int $categoryId, ?int $termId): ?int
    {
        if (! $termId) {
            return null;
        }

        $term = AcademicTerm::find($termId);
        $limitTermIds = [$termId];
        if ($term && $term->parent_id) {
            $limitTermIds[] = $term->parent_id;
        }

        $limit = ExamCategoryTermLimit::where('exam_category_id', $categoryId)
            ->whereIn('term_id', $limitTermIds)
            ->latest('id')
            ->first();

        $count = Exam::where('exam_category_id', $categoryId)
            ->where('term_id', $termId)
            ->where('id', '!=', $examId)
            ->count();

        if (! $limit || $limit->isUnlimited()) {
            return $count + 1;
        }

        if ($limit->max_occurrences === 0) {
            throw ValidationException::withMessages([
                'term_id' => 'برگزاری آزمون در این ترم ممنوع شده است (حداکثر ۰ بار).',
            ]);
        }

        if ($count >= $limit->max_occurrences) {
            throw ValidationException::withMessages([
                'term_id' => sprintf(
                    'تعداد برگزاری آزمون در این ترم به حداکثر (%d) رسیده است.',
                    $limit->max_occurrences
                ),
            ]);
        }

        return $count + 1;
    }

    private function enforceOnlineLessonExclusivity(array $validated): void
    {
        $examLessonSelected = ! empty($validated['lesson_id']);

        $booklets = $validated['booklets'] ?? [];
        $hasAnyBookletLesson = false;

        foreach ($booklets as $b) {
            if (! empty($b['lesson_id'])) {
                $hasAnyBookletLesson = true;
                break;
            }
        }

        if ($examLessonSelected && $hasAnyBookletLesson) {
            throw ValidationException::withMessages([
                'lesson_id' => 'انتخاب همزمان «درس آزمون» و «درس دفترچه‌ها» مجاز نیست.',
                'booklets.*.lesson_id' => 'در صورت انتخاب درس برای کل آزمون، درس دفترچه‌ها مجاز نیست.',
            ]);
        }
    }

    private function processExamContent(Request $request, string $field): ?array
    {
        $content = $request->input($field);
        $content = is_string($content) ? json_decode($content, true) : $content;

        $fileField = $field . '_file';
        if ($request->hasFile($fileField)) {
            $file = $request->file($fileField);
            $content = $content ?? [];
            $content['path'] = $this->storeExamFile($request, $file, $field);

            if (! isset($content['type'])) {
                $content['type'] = $file->getClientMimeType() === 'application/pdf' ? 'pdf' : 'image';
            }
        }

        return $content;
    }

    private function storeExamFile(Request $request, UploadedFile $file, string $prefix = ''): string
    {
        $schoolSlug = $this->resolveSchoolSlug($request);

        $filename = sprintf(
            'exam_%s_%s.%s',
            $prefix,
            uniqid(),
            $file->getClientOriginalExtension()
        );

        $directory = 'exam-files/' . $schoolSlug;

        return $file->storeAs($directory, $filename, 'public');
    }

    private function resolveSchoolSlug(Request $request): string
    {
        $user = $request->user();

        if (! empty($user?->school_id)) {
            $school = \App\Models\School::query()
                ->select(['id', 'slug'])
                ->find($user->school_id);

            if (! empty($school?->slug)) {
                return Str::slug($school->slug);
            }
        }

        $termId = $request->input('term_id');
        if (! empty($termId)) {
            $term = \App\Models\AcademicTerm::query()
                ->select(['id', 'school_id'])
                ->find($termId);

            if (! empty($term?->school_id)) {
                $school = \App\Models\School::query()
                    ->select(['id', 'slug'])
                    ->find($term->school_id);

                if (! empty($school?->slug)) {
                    return Str::slug($school->slug);
                }
            }
        }

        return 'default-school';
    }

    public function listStudentRelatedExams(
        int $studentUserId,
        ?string $from = null,
        ?string $to = null,
        bool $onlyOnline = true,
        bool $onlyPendingOrInProgress = true
    ): Builder
    {
        // ۱. بازیابی کلاس‌ها و پایه‌های فعال دانش‌آموز در ترم‌های جاری
        $enrollments = TermEnrollment::query()
            ->where('user_id', $studentUserId)
            ->active()
            ->whereTermIsActive()
            ->with(['schoolClass.academicLevel'])
            ->get();

        $studentClassIds = $enrollments
            ->pluck('class_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $studentLevelIds = $enrollments
            ->map(fn ($en) => $en->schoolClass?->academic_level_id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        // اگر دانش‌آموز در هیچ کلاسی/پایه‌ای ثبت‌نام فعال ندارد، دست‌خالی برگرد
        if (empty($studentClassIds) && empty($studentLevelIds)) {
            return Exam::query()->whereNull('exams.id');
        }

        $fromDt = $from ? Carbon::parse($from) : null;
        $toDt   = $to ? Carbon::parse($to) : null;
        $now    = now();

        // ۲. کوئری اصلی آزمون با Select امن و ستون‌های اولویت‌بندی پویا
        $query = Exam::query()
            ->select([
                'exams.id',
                'exams.name',
                'exams.description',
                'exams.lesson_id',
                'exams.min_passing_score',
                'exams.max_score',
                'exams.delivery_mode',
                'exams.exam_category_id',
                'exams.term_id',
                'exams.occurrence',
                'exams.created_by',
                'exams.created_at',
            ])
            ->with([
                'lesson:id,name',
                'category:id,title',
                'term:id,name,school_id,is_active,starts_at,ends_at',
                // فقط اطلاعات زمان‌بندی (بدون booklets/content/solutions)
                'onlineExamDetail:exam_id,starts_at,ends_at,time_limit_minutes,visible_at,answers_visible_at',
                // اگر خواستیم وضعیت نشست فعلی دانش‌آموز رو هم توی کارت آزمون نشون بدیم (مثلاً in_progress)
                'onlineExamSessions' => function ($sQuery) use ($studentUserId) {
                    $sQuery->where('student_id', $studentUserId)
                        ->select([
                            'id',
                            'exam_id',
                            'student_id',
                            'status',
                            'percent',
                            'started_at',
                            'submitted_at',
                            'time_used_seconds',
                            'duration_limit_seconds',
                            'attempt_number',
                        ]);
                },
            ]);

        if ($onlyOnline) {
            $query->where('delivery_mode', 'online');
        }

        // فیلتر بازه زمانی آنلاین + اعمال شرط انتشار (visible_at)
        $query->whereHas('onlineExamDetail', function ($detailQuery) use ($fromDt, $toDt, $now) {
            // شرط رویت: زمان انتشار نرسیده باشد، آزمون مخفی می‌ماند
            $detailQuery->where(function ($vq) use ($now) {
                $vq->whereNull('visible_at')
                    ->orWhere('visible_at', '<=', $now);
            });

            if ($fromDt) {
                $detailQuery->where('ends_at', '>=', $fromDt);
            }
            if ($toDt) {
                $detailQuery->where('starts_at', '<=', $toDt);
            }
        });

        // ۴. ماتریس دسترسی سطح و کلاس (Academic Level & School Class)
        $query->where(function ($matrix) use ($studentLevelIds, $studentClassIds) {
            // سناریو الف: فقط پایه دارد (بدون قید کلاس)
            $matrix->orWhere(function ($sub) use ($studentLevelIds) {
                $sub->whereHas('academicLevels', fn ($al) => $al->whereIn('academic_levels.id', $studentLevelIds))
                    ->whereDoesntHave('classes');
            });

            // سناریو ب: فقط کلاس دارد (بدون قید پایه)
            $matrix->orWhere(function ($sub) use ($studentClassIds) {
                $sub->whereHas('classes', fn ($c) => $c->whereIn('classes.id', $studentClassIds))
                    ->whereDoesntHave('academicLevels');
            });

            // سناریو ج: هم پایه دارد و هم کلاس => اشتراک هر دو (AND)
            $matrix->orWhere(function ($sub) use ($studentLevelIds, $studentClassIds) {
                $sub->whereHas('academicLevels', fn ($al) => $al->whereIn('academic_levels.id', $studentLevelIds))
                    ->whereHas('classes', fn ($c) => $c->whereIn('classes.id', $studentClassIds));
            });
        });

        // ۵. فیلتر وضعیت پاسخگویی (حذف آزمون‌های نهایی‌شده یا منقضی‌شده)
        if ($onlyPendingOrInProgress) {
            $query->whereDoesntHave('onlineExamSessions', function ($sessionQuery) use ($studentUserId) {
                $sessionQuery->where('student_id', $studentUserId)
                    ->whereIn('status', ['submitted', 'graded', 'expired']);
            });
        }

        // ۶. مرتب‌سازی سفارشی (Custom Sorting):
        // اولویت ۱: آزمون‌هایی که دانش‌آموز هنوز شرکت نکرده و مهلت زمان شرکت در آن‌ها همچنان باقی است (ends_at > now) -> امتیاز ۰
        // اولویت ۲: سایر آزمون‌ها -> امتیاز ۱
        // سپس مرتب‌سازی ثانویه بر اساس زمان شروع (starts_at) به صورت نزولی (یا صعودی بر حسب نیاز)

        $query->addSelect([
            'sorting_priority' => OnlineExamDetail::selectRaw("
                CASE
                    WHEN ends_at IS NULL OR ends_at > ? THEN 0
                    ELSE 1
                END
            ", [$now])
            ->whereColumn('online_exam_details.exam_id', 'exams.id')
            ->limit(1)
        ]);

        // اعمال ترتیب بر اساس اولویت شرکت‌نکرده‌ها و سپس تاریخ شروع به صورت صعودی/کاهشی
        $query->orderBy('sorting_priority', 'asc')
              ->orderBy(
                  OnlineExamDetail::select('starts_at')
                      ->whereColumn('online_exam_details.exam_id', 'exams.id')
                      ->limit(1),
                  'desc'
              );

        return $query;
    }

    public function getExamForStudent(int $examId): Exam
    {
        return Exam::query()
            ->whereKey($examId)
            ->with([
                'category:id,title',
                'lesson:id,name',
                'createdBy:id,first_name,last_name',
                'inPersonExamDetail',
                'onlineExamDetail' => function ($query) {
                    $query->without(['booklets', 'answerKeys']);
                },
                'classes:id,name',
                'academicLevels:id,name',
                'term.school:id,name,slug',
                'term.parentTerm:id,name',
            ])
            ->firstOrFail();
    }

    /**
     * محاسبه وضعیت زمانی آزمون با مرجعیت ساعت سرور
     */
    public function resolveTimingStatus(?OnlineExamDetail $detail): array
    {
        if (! $detail) {
            return [
                'state' => 'no_detail',
                'is_open' => false,
                'is_expired' => false,
            ];
        }

        $now = now();
        $startsAt = $detail->starts_at ? Carbon::parse($detail->starts_at) : null;
        $endsAt = $detail->ends_at ? Carbon::parse($detail->ends_at) : null;
        $visibleAt = $detail->visible_at ? Carbon::parse($detail->visible_at) : null;

        // آزمون در آینده است و هنوز شروع نشده
        if ($startsAt && $now->lessThan($startsAt)) {
            return [
                'state' => 'upcoming',
                'is_open' => false,
                'is_expired' => false,
                'starts_in_seconds' => $now->diffInSeconds($startsAt, false),
            ];
        }

        // مهلت آزمون به اتمام رسیده
        if ($endsAt && $now->greaterThan($endsAt)) {
            return [
                'state' => 'expired',
                'is_open' => false,
                'is_expired' => true,
                'expired_seconds_ago' => $now->diffInSeconds($endsAt, true),
            ];
        }

        // در حال برگزاری (پنجره آزمون باز است)
        if ($startsAt && $now->greaterThanOrEqualTo($startsAt) && (! $endsAt || $now->lessThanOrEqualTo($endsAt))) {
            return [
                'state' => 'running',
                'is_open' => true,
                'is_expired' => false,
                'ends_in_seconds' => $endsAt ? $now->diffInSeconds($endsAt, false) : null,
            ];
        }

        // آزمون بدون تاریخ محدودکننده (آزاد)
        return [
            'state' => 'open',
            'is_open' => true,
            'is_expired' => false,
            'ends_in_seconds' => null,
        ];
    }

    /**
     * ارسال پیام یادآوری/اطلاع‌رسانی به دانش‌آموزانی که هنوز در آزمون شرکت نکرده‌اند.
     *
     * @param Exam $exam
     * @param string|null $channel کانال خاص مثلا 'bale' یا null برای ارسال به تمام کانال‌های فعال کاربر
     * @return array آمار ارسال‌ها
     */
    public function notifyUnparticipatedStudents(Exam $exam, ?string $channel = 'bale'): array
    {
        $exam->loadMissing(['onlineExamDetail', 'lesson', 'classes', 'academicLevels']);

        // ۱. استخراج لیست دانش‌آموزان هدف (واجد شرایط که آزمون نداده‌اند)
        $students = $this->getEligibleUnparticipatedStudents($exam);

        if ($students->isEmpty()) {
            return [
                'total' => 0,
                'sent' => 0,
                'skipped' => 0,
                'failed' => 0,
                'students' => [],
            ];
        }

        // ۲. آماده‌سازی پیام شیک و دقیق (با پشتیبانی از Markdown برای بله)
        $examTitle = $exam->name ?? 'آزمون آنلاین';
        $lessonName = $exam->lesson?->name;

        // استفاده از استایل بولد مارک‌داون برای بله (**متن**)
        $title = "🔔 *یادآوری: {$examTitle}*";

        $bodyLines = [];
        if ($lessonName) {
            $bodyLines[] = "📚 درس: {$lessonName}";
        }

        $detail = $exam->onlineExamDetail;
        if ($detail?->ends_at) {
            $endsAtShamsi = $this->formatToPersianDate($detail->ends_at);
            $bodyLines[] = "⏳ مهلت پایانی: {$endsAtShamsi}";
        }

        if ($detail?->time_limit_minutes) {
            $bodyLines[] = "⏱ مدت پاسخگویی: {$detail->time_limit_minutes} دقیقه";
        }

        $bodyLines[] = "\nدانش‌آموز گرامی، شما هنوز در این آزمون شرکت نکرده‌اید. لطفاً پیش از اتمام مهلت اقدام فرمایید.";

        // لینک مستقیم به صفحه آزمون با فرمت مارک‌داون [متن لینک](آدرس)
        $frontendUrl = rtrim(config('app.frontend_url', config('app.url')), '/');
        $actionUrl = "{$frontendUrl}/student/online-exams/{$exam->id}";

        $bodyLines[] = "\n🔗 [شروع و مشاهده آزمون]({$actionUrl})";

        $body = implode("\n", $bodyLines);

        $message = new NotificationMessage(
            title: $title,
            body: $body,
            actionUrl: $actionUrl,
            actionText: 'شروع و مشاهده آزمون',
            data: [
                'exam_id' => $exam->id,
                'type' => 'exam_reminder',
            ]
        );






        // ۳. پیمایش و ارسال نوتیفیکیشن
        $stats = [
            'total' => $students->count(),
            'sent' => 0,
            'skipped' => 0, // کسانی که این کانال را ندارند (مثلاً bale_chat_id خالی است)
            'failed' => 0,
            'results' => [],
        ];

        foreach ($students as $student) {
            try {
                // اگر کانال خاصی مشخص شده باشد
                if ($channel) {
                    $channelInstance = $this->notificationManager->driver($channel);

                    if (! $channelInstance->isAvailableFor($student)) {
                        $stats['skipped']++;
                        $stats['results'][] = [
                            'user_id' => $student->id,
                            'status' => 'skipped',
                            'reason' => 'channel_unavailable',
                        ];
                        continue;
                    }

                    $channelInstance->send($student, $message);
                } else {
                    // ارسال روی تمام کانال‌های معتبر کاربر
                    $this->notificationManager->send($student, $message);
                }

                $stats['sent']++;
                $stats['results'][] = [
                    'user_id' => $student->id,
                    'status' => 'sent',
                ];
            } catch (\Throwable $e) {
                \Log::error('Exam notification failed for user', [
                    'exam_id' => $exam->id,
                    'user_id' => $student->id,
                    'error' => $e->getMessage(),
                ]);

                $stats['failed']++;
                $stats['results'][] = [
                    'user_id' => $student->id,
                    'status' => 'failed',
                    'error' => $e->getMessage(),
                ];
            }
        }

        return $stats;
    }

    /**
     * تبدیل تاریخ میلادی به تاریخ شمسی خوانا (سازگار با ورتا و PHP Intl)
     */
    private function formatToPersianDate(mixed $date): string
    {
        if (function_exists('verta')) {
            return \verta($date)->format('Y/m/d ساعت H:i');
        }

        if (class_exists(Verta::class)) {
            return Verta::instance($date)->format('Y/m/d ساعت H:i');
        }

        // فال‌بک بومی با IntlDateFormatter استاندارد PHP بدون نیاز به هیچ پکیج اضافی
        try {
            $timestamp = $date instanceof \DateTimeInterface ? $date->getTimestamp() : strtotime((string) $date);
            $formatter = new \IntlDateFormatter(
                'fa_IR@calendar=persian',
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT,
                'Asia/Tehran',
                \IntlDateFormatter::TRADITIONAL,
                'yyyy/MM/dd ساعت HH:mm'
            );
            return $formatter->format($timestamp) ?: (string) $date;
        } catch (\Throwable) {
            return (string) $date;
        }
    }

    /**
     * پیدا کردن دانش‌آموزانی که واجد شرایط این آزمون هستند اما آزمون را انجام نداده‌اند.
     */
    public function getEligibleUnparticipatedStudents(Exam $exam): \Illuminate\Support\Collection
    {
        $classIds = $exam->classes()->pluck('classes.id')->all();
        $academicLevelIds = $exam->academicLevels()->pluck('academic_levels.id')->all();

        // ۱. استخراج آی‌دی دانش‌آموزان واجد شرایط از ثبت‌نام‌های ترم جاری
        $enrollmentsQuery = TermEnrollment::query()
            ->active()
            ->whereTermIsActive()
            ->whereHas('schoolClass', function ($classQuery) use ($classIds, $academicLevelIds) {
                $classQuery->where(function ($sub) use ($classIds, $academicLevelIds) {
                    if (! empty($classIds) && empty($academicLevelIds)) {
                        $sub->whereIn('classes.id', $classIds);
                    } elseif (empty($classIds) && ! empty($academicLevelIds)) {
                        $sub->whereIn('academic_level_id', $academicLevelIds);
                    } elseif (! empty($classIds) && ! empty($academicLevelIds)) {
                        $sub->whereIn('classes.id', $classIds)
                            ->whereIn('academic_level_id', $academicLevelIds);
                    }
                });
            });

        $eligibleUserIds = $enrollmentsQuery->distinct()->pluck('user_id')->all();

        if (empty($eligibleUserIds)) {
            return collect();
        }

        // ۲. استخراج کاربرانی که قبلاً در این آزمون نشست تحویل‌شده، نمره‌داده‌شده یا منقضی دارند
        $participatedUserIds = OnlineExamSession::query()
            ->where('exam_id', $exam->id)
            ->whereIn('student_id', $eligibleUserIds)
            ->whereIn('status', ['submitted', 'graded', 'expired'])
            ->pluck('student_id')
            ->all();

        // ۳. حذف شرکت‌کنندگان از کل واجدین شرایط
        $unparticipatedUserIds = array_diff($eligibleUserIds, $participatedUserIds);

        if (empty($unparticipatedUserIds)) {
            return collect();
        }

        // ۴. بازگرداندن مدل‌های User هدف
        return User::query()
            ->whereIn('id', $unparticipatedUserIds)
            ->get();
    }
}
