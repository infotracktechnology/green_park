<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use App\Models\{AcademicYear, Exam, ExamAnswer, Student, Announcement, Attendance, Branch, ExamName, Options, Hostel, HostelRoom, InOutRegister, SickRoomEntry, HostelAttendance, HostelCourier, StudentLog, ExamSubjectReport, PhoneCard, Medical};
use Barryvdh\DomPDF\Facade\Pdf;
use App\Providers\CsvServiceProvider;
use Illuminate\Support\Facades\Response;

class ReportController extends Controller
{
    public function section_exam(Request $request)
    {
        $type = $request->query('type');
        $test_name = $request->test_name ?? 0;
        $branch = auth()->user()->branch;

        if ($type === 'overall') {
            $section = $request->section;
            $answers = DB::table('exam_answer')
                ->join('student as a', 'exam_answer.student_id', '=', 'a.student_id')
                ->where('exam_answer.testname', $test_name)
                ->where('a.section', $section)
                ->where('a.coaching_type', 'OFFLINE')
                ->when($branch, fn($q) => $q->where('a.campus', $branch))
                ->select([
                    'exam_answer.student_id',
                    'a.student_name',
                    'exam_answer.test_id',
                    'exam_answer.subject',
                    DB::raw('SUM(CASE WHEN exam_answer.mark = 4 THEN 1 ELSE 0 END) as right_count'),
                    DB::raw('SUM(CASE WHEN exam_answer.mark = -1 THEN 1 ELSE 0 END) as wrong_count'),
                    DB::raw('SUM(CASE WHEN exam_answer.mark = 0 THEN 1 ELSE 0 END) as left_count'),
                    DB::raw('SUM(exam_answer.mark) as total_mark'),
                    DB::raw('COUNT(*) * 4 as max_mark'),
                ])
                ->groupBy('exam_answer.student_id', 'a.student_name', 'exam_answer.test_id', 'exam_answer.subject')
                ->orderBy('exam_answer.test_id')
                ->orderBy('a.student_name')
                ->get();

            $subjects = $answers->pluck('subject')->unique()->values()->toArray();

            $results = $answers->groupBy('student_id')->map(function ($logs) use ($subjects) {
                $student = $logs->first();
                $bySubject = $logs->keyBy('subject');

                $subjectStats = collect($subjects)->mapWithKeys(function ($subject) use ($bySubject) {
                    $row = $bySubject->get($subject);
                    return [
                        $subject => [
                            'right'    => (int) ($row->right_count ?? 0),
                            'wrong'    => (int) ($row->wrong_count ?? 0),
                            'left'     => (int) ($row->left_count ?? 0),
                            'total'    => 0 + ($row->total_mark ?? 0),
                            'max_mark' => (int) ($row->max_mark ?? 0),
                        ],
                    ];
                });

                return [
                    'student_id'   => $student->student_id,
                    'student_name' => $student->student_name,
                    'test_id'      => $student->test_id,
                    'subjects'     => $subjectStats,
                    'total'        => $subjectStats->sum('total'),
                    'max_mark'     => $subjectStats->sum('max_mark'),
                ];
            })->values();

            $max_mark = $results->first()['max_mark'] ?? 0;

            return view('report.overall_print', compact('results', 'subjects', 'test_name', 'section', 'max_mark'));
        }

        if ($type === 'omr') {
            $section = $request->section;

            $answers = DB::table('exam_answer')
                ->join('student as a', 'exam_answer.student_id', '=', 'a.student_id')
                ->leftJoin('answer_key_upload_details as b', function ($join) {
                    $join->on('exam_answer.test_id', '=', 'b.test_id')
                        ->on('exam_answer.testname', '=', 'b.test_name');
                })
                ->where('exam_answer.testname', $test_name)
                ->where('a.section', $section)
                ->where('a.coaching_type', 'OFFLINE')
                ->when($branch, fn($q) => $q->where('a.campus', $branch))
                ->select([
                    'exam_answer.q_no',
                    'exam_answer.answer',
                    'exam_answer.answer_key',
                    'exam_answer.mark',
                    'exam_answer.student_id',
                    'a.student_name',
                    'exam_answer.subject',
                    'exam_answer.test_id',
                    'b.qtype',
                ])
                ->orderBy('exam_answer.test_id')
                ->orderBy('a.student_name')
                ->orderBy('exam_answer.q_no')
                ->get();

            $testIds = $answers->pluck('test_id')->unique()->values();

            $key_correction = $testIds->isNotEmpty()
                ? DB::table('key_corrections')
                ->where('academic_year', $this->academic_year)
                ->whereIn('testid', $testIds)
                ->pluck('key_correction', 'testid')
                : collect();

            return view('report.omr_print', compact('answers', 'test_name', 'key_correction', 'section'));
        }

        // 3. FILTER PAGE DATA (only runs when type is neither 'overall' nor 'omr')
        $category = Options::where('type', 'testcategory')->value('value') ?? [];

        $exams = $request->filled('testcategory')
            ? Exam::where('testcategory', $request->testcategory)
            ->where('academic_year', $this->academic_year)
            ->distinct()
            ->orderByDesc('exam_date')
            ->pluck('name')
            : [];

        $sections = $test_name
            ? DB::table('student')
            ->join('exam_answer as a', 'student.student_id', '=', 'a.student_id')
            ->where('a.testname', $test_name)
            ->whereNotNull('student.section')
            ->where('student.section', '!=', '')
            ->when($branch, fn($q) => $q->where('student.campus', $branch))
            ->select('student.section')
            ->distinct()
            ->orderBy('student.section')
            ->get()
            : collect();

        return view('report.section_exam', compact('category', 'exams', 'sections', 'test_name'));
    }
    public function LogReport(Request $request)
    {
        $students = [];
        $announcements = [];
        $exams = [];
        if ($request->has('branch')) {
            $students = Student::where('campus', $request->branch)->where('coaching_type', $request->coaching_type)->get();
            $announcements = Announcement::where('branch', 'like', '%' . $request->branch . '%')->where('coaching_type', 'like', '%' . $request->coaching_type . '%')->get()->map(function ($announcement) use ($students) {
                return ['title' => $announcement->title, 'seen' => count($announcement->student_ids), 'unseen' => $students->count() - count($announcement->student_ids)];
            });
            $exams = Exam::where('branch_id', 'like', '%' . $request->branch . '%')->where('coaching_type', 'like', '%' . $request->coaching_type . '%')->get()->map(function ($exam) use ($students) {
                $seen = DB::table('exam_answer')->where('test_id', $exam->id)->whereIn('student_id', $students->pluck('student_id')->toArray())->distinct('student_id')->count();
                return ['title' => $exam->name, 'seen' => $seen, 'unseen' => $students->count() - $seen];
            });
        }
        return view('report.logreport', compact('students', 'announcements', 'exams'));
    }

    public function ExaminationLogReport(Request $request)
    {
        $category = Options::where('type', 'testcategory')->first()->value ?? [];
        $exams = [];
        $stats = null;
        $students = [];
        $studentDetails = [];

        if ($request->has('testcategory')) {
            $exams = Exam::where('testcategory', $request->testcategory)
                ->where("academic_year", $this->academic_year)
                ->groupBy('name')->get();
        }

        $test_name = $request->examname;

        if ($test_name) {
            $exam = Exam::where('name', $test_name)->where('academic_year', $this->academic_year)->first();

            if ($exam) {
                $eligibleQuery = Student::where('academic_year', $this->academic_year);

                if ($exam->course) $eligibleQuery->where('course', $exam->course);
                if ($exam->branch) $eligibleQuery->whereIn('campus', explode(',', $exam->branch));
                if ($exam->coaching_type) $eligibleQuery->whereIn('coaching_type', explode(',', $exam->coaching_type));
                if ($exam->batch) $eligibleQuery->whereIn('batch', explode(',', $exam->batch));
                if ($exam->category) $eligibleQuery->whereIn('hostel_dayscholar', explode(',', $exam->category));
                if ($exam->gender && $exam->gender != 'All') $eligibleQuery->where('gender', $exam->gender);

                $eligibleStudentIds = $eligibleQuery->pluck('student_id')->toArray();

                $totalOnlineIds = ExamAnswer::whereIn('student_id', $eligibleStudentIds)->where('testname', $test_name)->groupBy('student_id')->pluck('student_id')->toArray();

                $startedStudentIds = ExamAnswer::where('testname', $test_name)
                    ->whereIn('student_id', $totalOnlineIds)
                    ->groupBy('student_id')->havingRaw('count(*) < ?', [$exam->total_questions])->pluck('student_id')->toArray();

                $finishedStudentIds = ExamAnswer::where('testname', $test_name)
                    ->whereIn('student_id', $totalOnlineIds)
                    ->groupBy('student_id')
                    ->havingRaw('count(*) = ?', [$exam->total_questions])
                    ->pluck('student_id')->toArray();

                $writingStudentIds = array_diff($startedStudentIds, $finishedStudentIds);
                $absentStudentIds = array_diff($eligibleStudentIds, $totalOnlineIds);

                $stats = [
                    'total_eligible' => count($eligibleStudentIds),
                    'total_online' => count($totalOnlineIds),
                    'total_writing' => count($writingStudentIds),
                    'total_finished' => count($finishedStudentIds),
                    'total_not_finished' => count($writingStudentIds),
                    'total_absent' => count($absentStudentIds)
                ];

                $studentDetails = [
                    'online' => Student::whereIn('student_id', $totalOnlineIds)->get(),
                    'writing' => Student::whereIn('student_id', $writingStudentIds)->get(),
                    'not_finished' => Student::whereIn('student_id', $writingStudentIds)->get(),
                    'finished' => Student::whereIn('student_id', $finishedStudentIds)->get(),
                    'absent' => Student::whereIn('student_id', $absentStudentIds)->get(),
                ];

                if ($request->filled('search')) {

                    $students = Student::whereIn('student_id', $eligibleStudentIds)
                        ->where(function ($query) use ($request) {
                            $query->where('student_id', 'like', '%' . $request->search . '%')
                                ->orWhere('student_name', 'like', '%' . $request->search . '%');
                        })
                        ->get();
                }
            }
        }

        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json([
                'status' => true,
                'category' => $category,
                'exams' => $exams,
                'stats' => $stats,
                'studentDetails' => $studentDetails,
                'test_name' => $test_name
            ], 200);
        }

        return view('report.examination_log_report', compact('category', 'exams', 'stats', 'students', 'test_name', 'studentDetails'));
    }

    public function examLogReport(Request $request)
    {
        $exams = ExamName::select('id', 'name')->where('coaching_type', '!=', 'OFFLINE')->orderBy('id', 'desc')->get();

        if ($request->isMethod('post')) {
            $student = Student::where('student_id', $request->student_id)->first();
            if (!$student) {
                return back()->with('error', 'Student not found');
            }
            $exam = ExamName::find($request->exam_id);
            $logs = StudentLog::where('student_id', $student->student_id)->whereRaw("action LIKE ?", ['%' . $exam->name . '%'])->orderBy('created_at')->get();

            if ($logs->isEmpty()) {
                return back()->with('error', 'This student did not attend the selected exam.');
            }

            $pdf = PDF::loadView('pdf.examlog', compact('student', 'logs', 'exam'));
            return $pdf->download('examlog.pdf');
        }
        return view('report.examlogreport', compact('exams'));
    }
    public function StudentResponseDownload(Request $request)
    {
        $examname = $request->examname;
        $student_id = $request->student_id;

        $exam = Exam::where('name', $examname)->where('academic_year', $this->academic_year)->first();
        if (!$exam) return back()->with('error', 'Exam not found.');

        $student = Student::where('student_id', $student_id)->first();
        if (!$student) return back()->with('error', 'Student not found.');

        $answers = ExamAnswer::where('testname', $examname)->where('student_id', $student_id)->get();

        $headers = [
            'Coaching Type',
            'Username',
            'Student Name',
            'Section',
            'Student ID',
            'Test ID',
            'Exam Name',
            'Exam Date',
        ];

        $maxQuestions = $exam->total_questions;

        for ($i = 1; $i <= $maxQuestions; $i++) {
            $headers[] = "A{$i}";
        }

        $row = [
            $student->coaching_type,
            $student->user_name,
            $student->student_name,
            $student->section,
            $student->student_id,
            $exam->id,
            $exam->name,
            $exam->exam_date,
        ];

        $answersByKey = $answers->keyBy('q_no');
        for ($i = 1; $i <= $maxQuestions; $i++) {
            $row[] = $answersByKey->get($i)->answer ?? 0;
        }

        $csvData = [$headers, $row];
        $filename = "Response_" . $student_id . "_" . $examname . ".csv";

        return response()->stream(function () use ($csvData) {
            $file = fopen('php://output', 'w');
            foreach ($csvData as $line) {
                fputcsv($file, $line);
            }
            fclose($file);
        }, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ]);
    }

    public function AttendanceReport(Request $request)
    {
        $courses = collect();
        $sections = collect();

        if ($request->filled('branch_id')) {

            $courses = Student::select('course')
                ->where('academic_year', $this->academic_year)
                ->where('campus', $request->branch_id)
                ->whereNotNull('course')
                ->where('course', '!=', '')
                ->distinct()
                ->orderBy('course')
                ->get();


            $sections = Attendance::select('section')
                ->where('academic_year', $this->academic_year)
                ->where('branch_id', $request->branch_id)
                ->whereNotNull('section')
                ->where('section', '!=', '')
                ->distinct()
                ->orderBy('section')
                ->get();
        }

        $attendances = collect([]);

        if ($request->filled('branch_id')) {
            $studentIds = Student::where('academic_year', $this->academic_year)
                ->where('campus', $request->branch_id)
                ->when($request->filled('course'), function ($q) use ($request) {
                    $q->where('course', $request->course);
                })
                ->when($request->filled('section'), function ($q) use ($request) {
                    $q->whereIn('section', (array) $request->section);
                })
                ->pluck('student_id');

            $attendanceQuery = Attendance::where('branch_id', $request->branch_id)
                ->where('academic_year', $this->academic_year)
                ->when($request->filled('section'), function ($q) use ($request) {
                    $q->whereIn('section', (array) $request->section);
                });


            if ($request->filled('date')) {
                $attendanceQuery->where('attendance_date', $request->date);
            }
            if ($studentIds->isNotEmpty()) {
                $attendanceQuery->whereIn('student_id', $studentIds);
            }

            $attendancesGrouped = $attendanceQuery->get()->groupBy('section');

            $attendances = $attendancesGrouped->map(function ($attendance, $section) use ($request) {
                $present = $attendance->where('status', 'P')->unique('student_id')->count();
                $absent = $attendance->where('status', 'A')->unique('student_id')->count();


                $studentAttendance = $attendance->groupBy('student_id');

                $morningPresent = 0;
                $morningAbsent = 0;
                $afternoonPresent = 0;
                $afternoonAbsent = 0;
                $present = 0;
                $absent = 0;

                $morningPresentStudentIds = [];
                $morningAbsentStudentIds = [];
                $afternoonPresentStudentIds = [];
                $afternoonAbsentStudentIds = [];
                $presentStudentIds = [];
                $absentStudentIds = [];

                foreach ($studentAttendance as $studentId => $records) {
                    $morning = $records->where('timing', 'Morning')->first();
                    $afternoon = $records->where('timing', 'Afternoon')->first();

                    if ($morning && $morning->status == 'P') {
                        $morningPresent++;
                        $morningPresentStudentIds[] = $studentId;
                    }

                    if ($morning && $morning->status == 'A') {
                        $morningAbsent++;
                        $morningAbsentStudentIds[] = $studentId;
                    }
                    if ($afternoon && $afternoon->status == 'P') {
                        $afternoonPresent++;
                        $afternoonPresentStudentIds[] = $studentId;
                    }

                    if ($afternoon && $afternoon->status == 'A') {
                        $afternoonAbsent++;
                        $afternoonAbsentStudentIds[] = $studentId;
                    }
                    if (
                        ($morning && $morning->status == 'P') ||
                        ($afternoon && $afternoon->status == 'P')
                    ) {
                        $present++;
                        $presentStudentIds[] = $studentId;
                    } elseif (
                        $morning &&
                        $afternoon &&
                        $morning->status == 'A' &&
                        $afternoon->status == 'A'
                    ) {
                        $absent++;
                        $absentStudentIds[] = $studentId;
                    }
                }


                $studentQuery = Student::where('section', $section)
                    ->where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch_id)
                    ->wherein('coaching_type', ['OFFLINE', 'ONLINE LIVE']);

                if ($request->filled('date')) {
                    $studentQuery->whereDate('admission_date', '<=', $request->date);
                }

                if ($request->filled('course')) {
                    $studentQuery->where('course', $request->course);
                }

                $boys = (clone $studentQuery)->where('gender', 'Male')->count();
                $girls = (clone $studentQuery)->where('gender', 'Female')->count();

                $studentNames = Student::whereIn('student_id', $presentStudentIds)->pluck('student_name');
                $absentStudentNames = Student::whereIn('student_id', $absentStudentIds)->pluck('student_name');
                $morningPresentStudents = Student::whereIn('student_id', $morningPresentStudentIds)->pluck('student_name');
                $morningAbsentStudents = Student::whereIn('student_id', $morningAbsentStudentIds)->pluck('student_name');
                $afternoonPresentStudents = Student::whereIn('student_id', $afternoonPresentStudentIds)->pluck('student_name');
                $afternoonAbsentStudents = Student::whereIn('student_id', $afternoonAbsentStudentIds)->pluck('student_name');

                return [
                    'section' => $section,
                    'boys' => $boys,
                    'girls' => $girls,
                    'total' => $boys + $girls,
                    'morning_present' => $morningPresent,
                    'morning_absent' => $morningAbsent,
                    'afternoon_present' => $afternoonPresent,
                    'afternoon_absent' => $afternoonAbsent,
                    'present' => $present,
                    'absent' => $absent,
                    'present_students' => $studentNames->values()->toArray(),
                    'absent_students' => $absentStudentNames->values()->toArray(),
                    'morning_present_students' => $morningPresentStudents->values()->toArray(),
                    'morning_absent_students' => $morningAbsentStudents->values()->toArray(),
                    'afternoon_present_students' => $afternoonPresentStudents->values()->toArray(),
                    'afternoon_absent_students' => $afternoonAbsentStudents->values()->toArray(),
                ];
            });
            if ($request->filled('section')) {

                $selectedSections = array_values((array) $request->section);

                $attendances = $attendances->sortBy(function ($row) use ($selectedSections) {
                    return array_search($row['section'], $selectedSections);
                })->values();
            }
        }

        if ($request->wantsJson() || $request->is('api/*')) {
            $attendancesList = collect($attendances)->values()->map(function ($item) {
                if (is_string($item['present_students'] ?? null)) {
                    $item['present_students'] = json_decode($item['present_students'], true) ?? [];
                }
                if (is_string($item['absent_students'] ?? null)) {
                    $item['absent_students'] = json_decode($item['absent_students'], true) ?? [];
                }
                return $item;
            });

            return response()->json([
                'status' => true,
                'courses' => $courses->pluck('course'),
                'sections' => $sections->pluck('section'),
                'attendances' => $attendancesList
            ], 200);
        }

        return view('report.attendancereport', compact('attendances', 'sections', 'courses'));
    }

    public function MonthlyAttendanceReport(Request $request)
    {
        $branches = Branch::all();

        $sections = Student::when($request->branch_id, function ($q) use ($request) {
            return $q->where('campus', $request->branch_id);
        })->whereNotNull('section')->where('section', '!=', '')->distinct()->pluck('section');

        $courses = Student::where('academic_year', $this->academic_year)->where('course', '!=', '')->distinct()->pluck('course');

        $report_type = $request->input('report_type');
        $data = [];
        $summary = null;

        if ($request->has('branch_id') && $request->filled('start_date') && $request->filled('end_date') && $report_type) {

            $query = Attendance::where('branch_id', $request->branch_id)
                ->where('academic_year', $this->academic_year)
                ->whereBetween('attendance_date', [$request->start_date, $request->end_date]);

            if ($request->filled('section')) {
                $query->whereIn('section', $request->section);
            }

            if ($request->filled('course')) {
                $studentIds = Student::where('course', $request->course)
                    ->where('campus', $request->branch_id)
                    ->where('academic_year', $this->academic_year)
                    ->wherein('coaching_type', ['OFFLINE', 'ONLINE LIVE'])
                    ->pluck('student_id');
                $query->whereIn('student_id', $studentIds);
            }


            // 1. Section Wise
            if ($report_type == 'section') {
                $attendances = $query->get()->groupBy('section');
                $data = $attendances->map(function ($attendance, $section) use ($request) {
                    $present = $attendance->where('status', 'P')->count() * 0.5;
                    $absent = $attendance->where('status', 'A')->count() * 0.5;

                    $boysQuery = Student::where('section', $section)
                        ->where('academic_year', $this->academic_year)
                        ->where('campus', $request->branch_id)
                        ->wherein('coaching_type', ['OFFLINE', 'ONLINE LIVE'])
                        ->where('gender', 'Male')
                        ->whereDate('admission_date', '<=', $request->end_date);
                    if ($request->filled('course')) $boysQuery->where('course', $request->course);
                    $boys = $boysQuery->count();

                    $girlsQuery = Student::where('section', $section)
                        ->where('academic_year', $this->academic_year)
                        ->where('campus', $request->branch_id)
                        ->wherein('coaching_type', ['OFFLINE', 'ONLINE LIVE'])
                        ->where('gender', 'Female')
                        ->whereDate('admission_date', '<=', $request->end_date);
                    if ($request->filled('course')) $girlsQuery->where('course', $request->course);
                    $girls = $girlsQuery->count();

                    $totalMarked = $present + $absent;
                    $present_percentage = $totalMarked > 0 ? round(($present * 100) / $totalMarked, 2) : 0;
                    $absent_percentage = $totalMarked > 0 ? round(($absent * 100) / $totalMarked, 2) : 0;

                    return [
                        'section' => $section,
                        'boys' => $boys,
                        'girls' => $girls,
                        'total' => $boys + $girls,
                        'present' => $present,
                        'absent' => $absent,
                        'present_percentage' => $present_percentage,
                        'absent_percentage' => $absent_percentage
                    ];
                });
            }

            // 2. Student Wise
            elseif ($report_type == 'student') {
                $attendances = $query->get()->groupBy('student_id');
                $studentIds = $attendances->keys();
                $students = Student::withTrashed()->whereIn('student_id', $studentIds)->get()->keyBy('student_id');

                $data = $attendances->map(function ($attendance, $student_id) use ($students) {
                    $student = $students->get($student_id);
                    $present = $attendance->where('status', 'P')->count() * 0.5;
                    $absent = $attendance->where('status', 'A')->count() * 0.5;
                    $holidays = $attendance->where('status', 'H')->count() * 0.5;
                    $totalMarked = $present + $absent;

                    return [
                        'student_id' => $student_id,
                        'student_name' => $student->student_name ?? 'N/A',
                        'course' => $student->course ?? 'N/A',
                        'section' => $student->section ?? 'N/A',
                        'working_days' => $totalMarked,
                        'present' => $present,
                        'absent' => $absent,
                        'holidays' => $holidays,
                        'attendance_percentage' => $totalMarked > 0 ? round(($present / $totalMarked) * 100, 2) : 0
                    ];
                });
            }

            // 3. Course Wise
            elseif ($report_type == 'course') {
                $attendances = $query->get();
                $student_ids = $attendances->pluck('student_id')->unique();
                $students = Student::whereIn('student_id', $student_ids)->where('academic_year', $this->academic_year)->get()->keyBy('student_id');


                $grouped = $attendances->filter(function ($item) use ($students) {
                    return $students->has($item->student_id);
                })->groupBy(function ($item) use ($students) {
                    return $students[$item->student_id]->course;
                });

                $data = $grouped->map(function ($attendance, $course) use ($request) {
                    $present = $attendance->where('status', 'P')->count() * 0.5;
                    $absent = $attendance->where('status', 'A')->count() * 0.5;
                    $totalMarked = $present + $absent;

                    $total_students = Student::where('course', $course)
                        ->where('campus', $request->branch_id)
                        ->wherein('coaching_type', ['OFFLINE', 'ONLINE LIVE'])
                        ->where('academic_year', $this->academic_year)
                        ->count();

                    return [
                        'course' => $course,
                        'total_students' => $total_students,
                        'present' => $present,
                        'absent' => $absent,
                        'attendance_percentage' => $totalMarked > 0 ? round(($present / $totalMarked) * 100, 2) : 0
                    ];
                });
            }

            // 4. Branch Wise
            elseif ($report_type == 'branch') {
                $attendances = $query->get()->groupBy('branch_id');
                $branchesMap = Branch::pluck('name', 'id');

                $data = $attendances->map(function ($attendance, $branch_id) use ($branchesMap, $request) {
                    $present = $attendance->where('status', 'P')->count() * 0.5;
                    $absent = $attendance->where('status', 'A')->count() * 0.5;
                    $totalMarked = $present + $absent;

                    $totalStudentQuery = Student::where('campus', $branch_id)
                        ->where('academic_year', $this->academic_year)
                        ->whereIn('coaching_type', ['OFFLINE', 'ONLINE LIVE']);

                    if ($request->filled('course')) {
                        $totalStudentQuery->where('course', $request->course);
                    }
                    if ($request->filled('section')) {
                        $totalStudentQuery->whereIn('section', $request->section);
                    }

                    $total_students = $totalStudentQuery->count();

                    return [
                        'branch' => $branchesMap->get($branch_id) ?? 'N/A',
                        'total_students' => $total_students,
                        'present' => $present,
                        'absent' => $absent,
                        'attendance_percentage' => $totalMarked > 0 ? round(($present / $totalMarked) * 100, 2) : 0
                    ];
                });
            }

            // 5. Month Wise
            elseif ($report_type == 'month') {
                $attendances = $query->get()->groupBy('attendance_date');
                $student_ids = $query->get()->pluck('student_id')->unique();
                $studentNames = Student::whereIn('student_id', $student_ids)->pluck('student_name', 'student_id');

                $data = $attendances->map(function ($attendance, $date) use ($studentNames) {
                    $presentStudents = $attendance->where('status', 'P')->map(fn($a) => $studentNames->get($a->student_id) ?? $a->student_id)->unique()->values();
                    $absentStudents = $attendance->where('status', 'A')->map(fn($a) => $studentNames->get($a->student_id) ?? $a->student_id)->unique()->values();

                    return [
                        'date' => $date,
                        'present_count' => $attendance->where('status', 'P')->count() * 0.5,
                        'absent_count' => $attendance->where('status', 'A')->count() * 0.5,
                        'present_students' => json_encode($presentStudents),
                        'absent_students' => json_encode($absentStudents)
                    ];
                });
            }
        }

        return view('report.monthlyattendancereport', compact('branches', 'sections', 'courses', 'report_type', 'summary', 'data'));
    }

    public function BatchList(Request $request)
    {
        $report = Student::join('branch as b', 'student.campus', '=', 'b.id')
            ->selectRaw(" b.name as campus, UPPER(TRIM(hostel_dayscholar)) as hostel_dayscholar, UPPER(TRIM(gender)) as gender, batch,section,COUNT(*) as strength,b.id")->where('section', '!=', '')->where('hostel_dayscholar', '!=', '')->where('academic_year', $this->academic_year)->groupBy('b.name', 'hostel_dayscholar', 'gender', 'batch', 'section')->orderBy('b.id')->orderByRaw("FIELD( CONCAT(UPPER(TRIM(hostel_dayscholar)),'-',UPPER(TRIM(gender)) ),'DAYSCHOLAR-MALE','HOSTEL-MALE','DAYSCHOLAR-FEMALE','HOSTEL-FEMALE')")->orderBy('batch')->orderByRaw("REGEXP_SUBSTR(section, '^[^0-9]+')")->orderByRaw("CAST(REGEXP_SUBSTR(section, '[0-9]+$') AS UNSIGNED)")->get();

        return view('report.batchlist', compact('report'));
    }
    public function SectionList(Request $request)
    {
        $user = auth()->user();
        $userType = strtolower(trim($user->type ?? ''));
        if ($userType === 'admin') {
            $branches_list = Branch::all();
        } else {
            $branchIds = array_filter(explode(',', $user->branch_ids ?? ''));
            if (empty($branchIds) && $user->branch) {
                $branchIds = [$user->branch];
            }
            $branches_list = Branch::whereIn('id', $branchIds)->get();
        }
        $branch = $request->branch ?? 0;
        $course = $request->course ?? 0;
        $data = Student::join('branch as b', 'student.campus', '=', 'b.id')
            ->selectRaw("
        b.name as campus,
        batch,
        section,
        COUNT(*) as total,
        b.id,
        CASE
            WHEN b.id = 4 THEN CONCAT(gender, '-HOSTEL')
            ELSE CONCAT(gender, '-', hostel_dayscholar)
        END AS gender,

        SUM(ac_nonac='AC') as ac,
        SUM(ac_nonac='NON AC') as nonac,

        SUM(board_of_study_XII_std='SB') as sb,
        SUM(board_of_study_XII_std!= 'SB') as cbse,

        SUM(gender='Male') as boys,
        SUM(gender='Female') as girls,

        hostel_dayscholar,
        coaching_type
    ")
            ->where('academic_year', $this->academic_year)
            ->where('b.id', $branch)
            ->where('course', $course)
            ->groupBy('section', 'coaching_type')
            ->when((int) $branch !== 4, function ($query) {
                $query->orderBy('hostel_dayscholar');
            })
            ->orderByRaw("FIELD(gender, 'Male', 'Female')")
            ->orderByRaw("REGEXP_SUBSTR(section, '^[^0-9]+')")
            ->orderByRaw("CAST(REGEXP_SUBSTR(section, '[0-9]+$') AS UNSIGNED)")
            ->get();

        $offline = $data->where('coaching_type', 'OFFLINE')->groupBy('gender');
        $online = $data->whereIn('coaching_type', [
            'ONLINE',
            'ONLINE LIVE',
            'ONLINE RECORDED',
            'TEST BATCH'
        ])->values();

        $boardTables = collect();
        if ((int) $branch === 1) {
            $boardTables = Student::query()
                ->selectRaw("section, batch, CASE WHEN board_of_study_XII_std = 'SB' THEN 'SB' ELSE 'CBSE' END as board, SUM(ac_nonac = 'AC') as ac, SUM(ac_nonac = 'NON AC') as nonac, COUNT(*) as total")
                ->where('campus', 1)
                ->where('academic_year', $this->academic_year)
                ->where('course', $course)
                ->where('coaching_type', 'OFFLINE')
                ->where('gender', 'Female')
                ->where('hostel_dayscholar', 'HOSTEL')
                ->groupBy('section', 'batch', 'board')
                ->orderBy('section')
                ->get()
                ->groupBy('board');
        }

        $stateBoardData = $boardTables->get('SB', collect());
        $cbseData = $boardTables->get('CBSE', collect());

        $grouped = $data->groupBy(['gender']);

        if ($request->isMethod('post')) {
            $section = $request->section;
            $branchId = $request->branch;
            $courseName = $request->course;
            $branch = Branch::findOrFail($branchId);
            $branchname = $branch->name;
            $students = Student::where('campus', $branchId)->where('course', $courseName)->where('section', $section)->where('academic_year', $this->academic_year)->orderBy('student_name')->get();
            $pdf = Pdf::loadView("pdf.$request->view", compact('students', 'branchname', 'section'));
            return $pdf->download("$section-$request->view.pdf");
        }

        return view('report.sectionlist', compact('grouped', 'offline', 'online', 'branches_list', 'stateBoardData', 'cbseData'));
    }
    public function ExaminationAnalysis(Request $request)
    {
        $category = Options::where('type', 'testcategory')->first()->value ?? [];
        $exams = [];

        if ($request->has('testcategory')) {
            $exams = Exam::where('testcategory', $request->testcategory)->where("academic_year", $this->academic_year)->select('name')->distinct()->get()->pluck('name');
        }

        return view('report.examinationanalysis', compact('category', 'exams'));
    }
    public function LeastAttempted(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $answers = ExamAnswer::where('testname', $request->test_name)->selectRaw("q_no, COUNT(student_id) AS total, SUM(answer > 0) AS least")->groupBy('q_no')->get();

        $csvData = [['Title', 'Least Attempted Questions'], ['Exam Name', $exam->name], [], ['S.NO', 'Q.NO', 'PERCENTAGE']];

        foreach ($answers as $key => $a) $csvData[] = [$key + 1, $a->q_no, round(($a->least / $a->total) * 100, 2)];

        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Least_Attempted_Questions.csv"']);
    }

    public function CommonTrackTopper(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $subjects = array_map('trim', explode(',', strtoupper($exam->subject_name)));

        $sumExp = collect($subjects)->map(fn($s) => "SUM(IF(subject='$s', mark, 0)) AS `$s`")->implode(',');

        $answers = ExamAnswer::where('testname', $request->test_name)->selectRaw("student_id, SUM(mark) AS total, $sumExp")->groupBy('student_id')->orderByDesc('total')->get();

        $csvData = [['Title', 'Common Track Topper'], ['Exam Name', $exam->name], [], array_merge(['Student ID', 'Student Name', 'Branch', 'Exam Date', 'Batch'], $subjects, ['Total'])];
        foreach ($answers as $a) {
            $row = [$a->student_id, $a->student?->student_name, $a->student?->branch?->name, $exam->exam_date, $a->student?->batch];
            foreach ($subjects as $s) $row[] = $a->$s ?? 0;
            $row[] = $a->total;
            $csvData[] = $row;
        }
        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="SUbject_Wise_Marks.csv"']);
    }

    public function ErrorList(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $subjects = array_map('trim', explode(',', strtoupper($exam->subject_name)));

        $expr = collect($subjects)->map(fn($s) => "GROUP_CONCAT(IF(mark=-1 AND subject='$s', q_no, NULL) SEPARATOR '|') AS `{$s}WRONGLY`, GROUP_CONCAT(IF(mark=0 AND subject='$s', q_no, NULL) SEPARATOR '|') AS `{$s}NOT ATTEMPTED`")->implode(',');
        $answers = ExamAnswer::where('testname', $request->test_name)->selectRaw("student_id, SUM(mark) AS total, $expr")->groupBy('student_id')->orderByDesc('total')->get();

        $headers = [];
        foreach ($subjects as $s) {
            $headers[] = "{$s} WRONGLY";
            $headers[] = "{$s} NOT ATTEMPTED";
        }
        $csvData = [['Title', 'Error List'], ['Exam Name', $exam->name], [], array_merge(['Student ID', 'Student Name', 'Branch', 'Exam Date', 'Batch', 'Total'], $headers)];

        foreach ($answers as $a) {
            $row = [$a->student_id, $a->student?->student_name, $a->student?->branch?->name, $exam->exam_date, $a->student?->batch, $a->total];
            foreach ($subjects as $s) {
                $row[] = $a->{"{$s}WRONGLY"} ?? '';
                $row[] = $a->{"{$s}NOT ATTEMPTED"} ?? '';
            }
            $csvData[] = $row;
        }


        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Error_List.csv"']);
    }

    public function SectionWiseTopper(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $subjects = array_map('trim', explode(',', strtoupper($exam->subject_name)));

        $expr = collect($subjects)->map(fn($s) => "SUM(IF(subject='$s' AND mark=4,1,0)) AS `{$s}_CORRECT`,SUM(IF(subject='$s' AND mark=-1,1,0)) AS `{$s}_WRONG`,SUM(IF(subject='$s' AND mark=0,1,0)) AS `{$s}_UNATTEMPTED`,COUNT(IF(subject='$s',1,NULL)) AS `{$s}_TOTAL`,SUM(IF(subject='$s',mark,0)) AS `{$s}_MARK`")->implode(',');


        $answers = ExamAnswer::join('student as s', 'exam_answer.student_id', '=', 's.student_id')->where('testname', $request->test_name)->selectRaw("exam_answer.student_id, s.student_name, s.campus, s.batch, s.section,SUM(IF(mark=4,1,0)) AS overall_correct,SUM(IF(mark=-1,1,0)) AS overall_wrong,SUM(IF(mark=0,1,0)) AS overall_unattempted,COUNT(*) AS overall_total,SUM(mark) AS total,$expr")->where('s.section', '!=', '')->groupBy('exam_answer.student_id')->orderBy('s.section')->orderByDesc('total')->get();

        $csvHeaders = ['Section', 'Student ID', 'Student Name', 'Branch', 'Batch', 'Exam Date', 'Overall Correct', 'Overall Wrong', 'Overall UnAttempted', 'Overall Total', 'Overall Percentage'];

        foreach ($subjects as $s) {
            $csvHeaders = array_merge($csvHeaders, ["{$s} Correct", "{$s} Wrong", "{$s} UnAttempted", "{$s} Total", "{$s} Percentage"]);
        }

        $csvData = [
            ['Title', 'Section Wise Topper'],
            ['Exam Name', $exam->name],
            [],
            $csvHeaders
        ];

        $sectionToppers = $answers->groupBy('section')->map(fn($group) => $group->sortByDesc('total')->first());

        foreach ($sectionToppers as $a) {
            $branch = Branch::find($a->campus);
            $overallPct = round(($a->overall_correct / $a->overall_total) * 100, 2);
            $row = [$a->section, $a->student_id, $a->student_name, $branch?->name, $a->batch, $exam->exam_date, $a->overall_correct, $a->overall_wrong, $a->overall_unattempted, $a->total, $overallPct];
            foreach ($subjects as $s) {
                $mark = $a->{"{$s}_CORRECT"} ?? 0;
                $total = $a->{"{$s}_TOTAL"} ?: 0;
                $total_mark = $a->{"{$s}_MARK"} ?: 0;
                $per = round(($mark / $total) * 100, 2);
                array_push($row, $mark, $a->{"{$s}_WRONG"} ?? 0, $a->{"{$s}_UNATTEMPTED"} ?? 0, $total_mark, $per);
            }
            $csvData[] = $row;
        }

        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Section_Wise_Topper.csv"']);
    }

    public function SubjectWiseMarks(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $subjects = array_map('trim', explode(',', strtoupper($exam->subject_name)));

        $expr = collect($subjects)->map(fn($s) => "SUM(IF(subject='$s' AND mark=4,1,0)) AS `{$s}_CORRECT`,SUM(IF(subject='$s' AND mark=-1,1,0)) AS `{$s}_WRONG`,SUM(IF(subject='$s' AND mark=0,1,0)) AS `{$s}_UNATTEMPTED`,COUNT(IF(subject='$s',1,NULL)) AS `{$s}_TOTAL`,SUM(IF(subject='$s',mark,0)) AS `{$s}_MARK`")->implode(',');

        $answers = ExamAnswer::where('testname', $request->test_name)->selectRaw("student_id,SUM(IF(mark=4,1,0)) AS overall_correct,SUM(IF(mark=-1,1,0)) AS overall_wrong,SUM(IF(mark=0,1,0)) AS overall_unattempted,COUNT(*) AS overall_total,SUM(mark) AS total,$expr")->groupBy('student_id')->orderByDesc('total')->get();

        $overallRanks = $answers->sortByDesc('total')->values()->mapWithKeys(fn($a, $i) => [$a->student_id => $i + 1]);

        $subjectRanks = [];
        foreach ($subjects as $s) {
            $subjectRanks[$s] = $answers->sortByDesc("{$s}_MARK")->values()->mapWithKeys(fn($a, $i) => [$a->student_id => $i + 1]);
        }

        $csvHeaders = ['Student ID', 'Student Name', 'Branch', 'Batch', 'Section', 'Exam Date', 'Overall Correct', 'Overall Wrong', 'Overall UnAttempted', 'Overall Total', 'Overall Percentage', 'Overall Rank'];
        foreach ($subjects as $s) {
            $csvHeaders = array_merge($csvHeaders, ["{$s} Correct", "{$s} Wrong", "{$s} UnAttempted", "{$s} Total", "{$s} Percentage", "{$s} Rank"]);
        }
        $csvData = [['Title', 'Subject Wise Marks'], ['Exam Name', $exam->name], [], $csvHeaders];
        foreach ($answers as $a) {
            $overallPct = round(($a->overall_correct / $a->overall_total) * 100, 2);
            $row = [$a->student_id, $a->student?->student_name, $a->student?->branch?->name, $a->student?->batch, $a->student?->section, $exam->exam_date, $a->overall_correct, $a->overall_wrong, $a->overall_unattempted, $a->total, $overallPct, $overallRanks[$a->student_id] ?? ''];
            foreach ($subjects as $s) {
                $mark = $a->{"{$s}_CORRECT"} ?? 0;
                $total = $a->{"{$s}_TOTAL"} ?: 0;
                $total_mark = $a->{"{$s}_MARK"} ?: 0;
                $per = $total ? round(($mark / $total) * 100, 2) : 0;
                array_push($row, $mark, $a->{"{$s}_WRONG"} ?? 0, $a->{"{$s}_UNATTEMPTED"} ?? 0, $total_mark, $per, $subjectRanks[$s][$a->student_id] ?? '');
            }
            $csvData[] = $row;
        }
        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Subject_Wise_Marks.csv"']);
    }

    public function BranchWiseMarks(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();
        if (!$exam) return back()->with('error', 'Exam not found.');
        $testcategory = strtoupper($exam->testcategory);

        $ranges = match ($testcategory) {
            'GRAND TEST' => [[700, 720], [651, 659], [601, 650], [551, 600], [501, 550], [451, 500], [351, 450], [251, 350], [151, 250], [1, 150]],
            'WEEKEND (PHYSICS)' => [[91, 120], [61, 90], [31, 60], [1, 30]],
            'WEEKEND (CHEMISTRY)' => [[141, 180], [101, 140], [51, 100], [1, 50]],
            'WEEKEND (BOTANY)' => [[221, 240], [201, 220], [181, 200], [121, 180], [61, 120], [1, 60]],
            'WEEKEND (ZOOLOGY)' => [[221, 240], [201, 220], [181, 200], [121, 180], [61, 120], [1, 60]],
            'CUMULATIVE (PHYZOO)' => [[351, 400], [301, 350], [251, 300], [201, 250], [151, 200], [101, 150], [1, 100]],
            'CUMULATIVE (CHEBOT)' => [[351, 400], [301, 350], [251, 300], [201, 250], [151, 200], [101, 150], [1, 100]],
            default => [[101, 120], [81, 100], [61, 80], [41, 60], [21, 40], [1, 20]],
        };


        $rangeExprs = collect($ranges)->map(function ($r) {
            [$low, $high] = $r;
            return "sum(if(c.total BETWEEN {$low} AND {$high}, 1, 0)) AS `{$high}-{$low}`";
        })->implode(',');

        $csvHeaders = ['S.No', 'Branch Name', 'Actual STR', 'Appeared STR', 'AB', 'Max Marks', 'Min Marks'];
        foreach ($ranges as $r) {
            $csvHeaders = array_merge($csvHeaders, ["{$r[0]}-{$r[1]}"]);
        }

        $studentmark = ExamAnswer::where('testname', $request->test_name)->selectRaw("student_id,SUM(mark) AS total")->groupBy('student_id');

        $results = Branch::join('student as b', 'branch.id', '=', 'b.campus')->leftJoinSub($studentmark, 'c', fn($join) => $join->on('c.student_id', '=', 'b.student_id'))->selectRaw("branch.name,count(b.student_id)actual_str,count(c.student_id)appeared_str,max(c.total)max_marks,min(c.total)min_marks,$rangeExprs")->groupBy('branch.name')->orderBy('branch.name')->get();

        $csvData = [
            ['Title', 'Branch Wise Marks'],
            ['Exam Name', $exam->name],
            [],
            $csvHeaders
        ];
        foreach ($results as $k => $r) {
            $row = [$k + 1, $r->name, $r->actual_str, $r->appeared_str, $r->actual_str - $r->appeared_str, $r->max_marks, $r->min_marks];
            foreach ($ranges as $range) {
                $row[] = $r->{"{$range[0]}-{$range[1]}"} ?? 0;
            }
            $csvData[] = $row;
        }
        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Branch_Wise_Marks_Analysis.csv"']);
    }

    public function SectionWiseMarks(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();
        if (!$exam) return back()->with('error', 'Exam not found.');
        $testcategory = strtoupper($exam->testcategory);

        $ranges = match ($testcategory) {
            'GRAND TEST' => [[700, 720], [651, 659], [601, 650], [551, 600], [501, 550], [451, 500], [351, 450], [251, 350], [151, 250], [1, 150]],
            'WEEKEND (PHYSICS)' => [[91, 120], [61, 90], [31, 60], [1, 30]],
            'WEEKEND (CHEMISTRY)' => [[141, 180], [101, 140], [51, 100], [1, 50]],
            'WEEKEND (BOTANY)' => [[221, 240], [201, 220], [181, 200], [121, 180], [61, 120], [1, 60]],
            'WEEKEND (ZOOLOGY)' => [[221, 240], [201, 220], [181, 200], [121, 180], [61, 120], [1, 60]],
            'CUMULATIVE (PHYZOO)' => [[351, 400], [301, 350], [251, 300], [201, 250], [151, 200], [101, 150], [1, 100]],
            'CUMULATIVE (CHEBOT)' => [[351, 400], [301, 350], [251, 300], [201, 250], [151, 200], [101, 150], [1, 100]],
            default => [[101, 120], [81, 100], [61, 80], [41, 60], [21, 40], [1, 20]],
        };

        $rangeExprs = collect($ranges)->map(function ($r) {
            [$low, $high] = $r;
            return "sum(if(c.total BETWEEN {$low} AND {$high}, 1, 0)) AS `{$low}-{$high}`";
        })->implode(',');

        $csvHeaders = ['S.No', 'Section', 'Actual STR', 'Appeared STR', 'AB', 'Max Marks', 'Min Marks'];
        foreach ($ranges as $r) {
            $csvHeaders = array_merge($csvHeaders, ["{$r[0]}-{$r[1]}"]);
        }

        $studentmark = ExamAnswer::where('testname', $request->test_name)->selectRaw("student_id,SUM(mark) AS total")->groupBy('student_id');

        $results = Student::joinSub($studentmark, 'c', fn($join) => $join->on('c.student_id', '=', 'student.student_id'))->selectRaw("student.section,count(student.student_id)actual_str,count(c.student_id)appeared_str,max(c.total)max_marks,min(c.total)min_marks,$rangeExprs")->where('student.section', '!=', '')->groupBy('student.section')->orderBy('student.section')->get();

        $csvData = [
            ['Title', 'Section Wise Marks'],
            ['Exam Name', $exam->name],
            [],
            $csvHeaders
        ];
        foreach ($results as $k => $r) {
            $row = [$k + 1, $r->section, $r->actual_str, $r->appeared_str, $r->actual_str - $r->appeared_str, $r->max_marks, $r->min_marks];
            foreach ($ranges as $range) {
                $row[] = $r->{"{$range[0]}-{$range[1]}"} ?? 0;
            }
            $csvData[] = $row;
        }
        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Section_Wise_Marks_Analysis.csv"']);
    }
    public function OverallMarkAnalysis(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) return back()->with('error', 'Exam not found.');

        $subjects = array_map('trim', explode(',', strtoupper($exam->subject_name)));

        $expr = collect($subjects)->map(fn($s) => "SUM(IF(subject='$s' AND mark=4,1,0)) AS `{$s}_CORRECT`,SUM(IF(subject='$s' AND mark=-1,1,0)) AS `{$s}_WRONG`,SUM(IF(subject='$s' AND mark=0,1,0)) AS `{$s}_UNATTEMPTED`,SUM(IF(subject='$s',mark,0)) AS `{$s}_MARK`")->implode(',');

        $answers = ExamAnswer::from('exam_answer as ea')
            ->leftJoin('answer_key_upload_details as ak', function ($join) use ($request) {
                $join->on('ak.test_id', '=', 'ea.test_id')
                    ->where('ak.test_name', '=', $request->test_name);
            })
            ->where('ea.testname', $request->test_name)
            ->selectRaw("
                ea.student_id,
                ea.mode,
                SUM(IF(ea.mark=4,1,0)) AS overall_correct,
                SUM(IF(ea.mark=-1,1,0)) AS overall_wrong,
                SUM(IF(ea.mark=0,1,0)) AS overall_unattempted,
                COUNT(*) AS overall_total,
                SUM(ea.mark) AS total,
                ea.test_id,
                MAX(ak.qtype) AS question_type,
                MAX(ak.qorder) AS question_order,
                $expr
            ")
            ->groupBy('ea.student_id', 'ea.test_id', 'ea.mode')
            ->orderByDesc('total')
            ->get();



        $csvHeaders = ['SID', 'MODE', 'STUDENT NAME', 'CAMPUS', 'GENDER', 'CTYPE', 'SEC', 'BATCH', 'TESTID', 'QUESTION TYPE', 'QUESTION ORDER', 'TOTAL QUESTIONS', 'EXAM DATE', 'NET TOTAL'];

        foreach ($subjects as $s) {
            $csvHeaders = array_merge($csvHeaders, ["{$s} Correct", "{$s} Wrong", "{$s} UnAttempted", "{$s} Total"]);
        }

        $csvData = [['Title', 'Subject Wise Marks'], ['Exam Name', $exam->name], [], $csvHeaders];
        foreach ($answers as $a) {
            $row = [$a->student_id, $a->mode, $a->student?->student_name, $a->student?->branch?->name, $a->student?->gender, $a->student?->coaching_type, $a->student?->section, $a->student?->batch, $a->test_id, $a->question_type, $a->question_order, $exam->total_questions, $exam->exam_date, $a->total];
            foreach ($subjects as $s) {
                $row = array_merge($row, [$a->{"{$s}_CORRECT"} ?? 0, $a->{"{$s}_WRONG"} ?? 0, $a->{"{$s}_UNATTEMPTED"} ?? 0, $a->{"{$s}_MARK"} ?? 0]);
            }
            $csvData[] = $row;
        }

        return response(CsvServiceProvider::export($csvData), 200, ['Content-Type' => 'text/csv', 'Content-Disposition' => 'attachment; filename="Overall_Marks_Analysis.csv"']);
    }
    public function RangeReport(Request $request)
    {
        $test_name = $request->test_name;

        if (!$test_name) {
            return back()->with('error', 'Please select exam name.');
        }

        $results = DB::table('exam_answer as ea')
            ->join('student as s', 's.student_id', '=', 'ea.student_id')
            ->where('ea.testname', $test_name)
            ->where('ea.academic_year', $this->academic_year)
            ->select('ea.student_id', 's.student_name', 's.coaching_type')
            ->selectRaw('SUM(COALESCE(ea.mark, 0)) as total_mark')
            ->groupBy('ea.student_id', 's.student_name', 's.coaching_type')
            ->orderByDesc('total_mark')
            ->get();

        $coachingTypes = $results
            ->pluck('coaching_type')
            ->filter()
            ->map(function ($type) {
                return strtoupper(trim($type));
            })
            ->unique()
            ->implode(' / ');

        $firstMark = $results->max(function ($student) {
            return (float) $student->total_mark;
        });

        $rangeMarks = $request->input('range_mark', []);
        $rangeMarks = collect($rangeMarks)->filter(function ($mark) {
            return is_numeric($mark);
        })
            ->map(function ($mark) {
                return (float) $mark;
            })->unique()->sortDesc()->values();

        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $test_name)->first();

        if (!$exam) {
            return back()->with('error', 'Exam not found.');
        }

        $questionCount = DB::table('exam_answer')->where('testname', $test_name)->where('academic_year', $this->academic_year)
            ->where(function ($query) {
                $query->whereNull('answer_key')
                    ->orWhere('answer_key', '!=', 'DEL');
            })
            ->distinct()
            ->count('q_no');

        $totalMark = $questionCount * 4;

        $rangeReport = collect();
        foreach ($rangeMarks as $range) {
            $count = $results
                ->filter(function ($student) use ($range) {
                    return (float) $student->total_mark >= $range;
                })->count();

            if ($range == $totalMark) {
                $rangeText = $range . ' / ' . $totalMark;
            } else {
                $rangeText = $range . ' AND ABOVE';
            }

            $rangeReport->push([
                'range' => $rangeText,
                'count' => $count,
            ]);
        }

        $pdf = Pdf::loadView('pdf.range_report', ['test_name'   => $test_name, 'firstMark'   => $firstMark, 'rangeReport' => $rangeReport, 'totalMark'   => $totalMark, 'coachingTypes' => $coachingTypes]);

        return $pdf->download('Range_Report_' . $test_name . '.pdf');
    }
    public function getSubjectRangeSubjects(Request $request)
    {
        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $request->test_name)->first();

        if (!$exam) {
            return response()->json(['status' => false, 'subjects' => []]);
        }
        $subjects = [];
        if ($exam->physics_questions !== null) {
            $subjects[] = 'physics';
        }
        if ($exam->chemistry_questions !== null) {
            $subjects[] = 'chemistry';
        }
        if ($exam->botany_questions !== null) {
            $subjects[] = 'botany';
        }
        if ($exam->zoology_questions !== null) {
            $subjects[] = 'zoology';
        }
        if ($exam->biology_questions !== null) {
            $subjects[] = 'biology';
        }
        return response()->json(['status' => true, 'subjects' => $subjects]);
    }
    public function SubjectRangeReport(Request $request)
    {
        $test_name = $request->test_name;

        if (!$test_name) {
            return back()->with('error', 'Please select exam name.');
        }

        $exam = Exam::where('academic_year', $this->academic_year)->where('name', $test_name)->first();
        if (!$exam) {
            return back()->with('error', 'Exam not found.');
        }
        $subjects = collect(explode(',', $exam->subject_name))
            ->map(fn($subject) => trim($subject))
            ->filter()
            ->unique()
            ->values();

        $hasSubject = fn($subject) => $subjects->contains($subject);

        $subjectTotals = DB::table('exam_answer')
            ->where('test_id', $exam->testid)
            ->where('academic_year', $this->academic_year)
            ->where(function ($query) {
                $query->whereNull('answer_key')
                    ->orWhere('answer_key', '!=', 'DEL');
            })
            ->whereNotNull('mark')
            ->selectRaw('subject, COUNT(DISTINCT q_no) * 4 AS total')
            ->groupBy('subject')
            ->pluck('total', 'subject');

        $physicsTotal = $hasSubject('Physics')
            ? ($subjectTotals['PHYSICS'] ?? 0)
            : 0;

        $chemistryTotal = $hasSubject('Chemistry')
            ? ($subjectTotals['CHEMISTRY'] ?? 0)
            : 0;

        $botanyTotal = $hasSubject('Botany')
            ? ($subjectTotals['BOTANY'] ?? 0)
            : 0;

        $zoologyTotal = $hasSubject('Zoology')
            ? ($subjectTotals['ZOOLOGY'] ?? 0)
            : 0;

        $biologyTotal = $hasSubject('Biology')
            ? ($subjectTotals['BIOLOGY'] ?? 0)
            : 0;



        $overallTotal   = $physicsTotal + $chemistryTotal + $botanyTotal + $zoologyTotal + $biologyTotal;

        $makeCondition = fn($subject) =>
        "ea.subject = '{$subject}'";

        $phyCond = $hasSubject('Physics')
            ? $makeCondition('PHYSICS')
            : "1 = 0";

        $chemCond = $hasSubject('Chemistry')
            ? $makeCondition('CHEMISTRY')
            : "1 = 0";

        $botCond = $hasSubject('Botany')
            ? $makeCondition('BOTANY')
            : "1 = 0";

        $zooCond = $hasSubject('Zoology')
            ? $makeCondition('ZOOLOGY')
            : "1 = 0";

        $bioCond = $hasSubject('Biology')
            ? $makeCondition('BIOLOGY')
            : "1 = 0";
        $students = DB::table('exam_answer as ea')->join('student as s', 's.student_id', '=', 'ea.student_id')->where('ea.testname', $test_name)->where('ea.academic_year', $this->academic_year)->where(function ($query) {
            $query->whereNull('ea.answer_key')->orWhere('ea.answer_key', '!=', 'DEL');
        })
            ->select('ea.student_id', 's.student_name', 's.coaching_type')
            ->selectRaw("SUM(CASE WHEN {$phyCond} THEN COALESCE(ea.mark, 0) ELSE 0 END) AS physics_mark")
            ->selectRaw("SUM(CASE WHEN {$chemCond} THEN COALESCE(ea.mark, 0) ELSE 0 END) AS chemistry_mark")
            ->selectRaw("SUM(CASE WHEN {$botCond} THEN COALESCE(ea.mark, 0) ELSE 0 END) AS botany_mark")
            ->selectRaw("SUM(CASE WHEN {$zooCond} THEN COALESCE(ea.mark, 0) ELSE 0 END) AS zoology_mark")
            ->selectRaw("SUM(CASE WHEN {$bioCond} THEN COALESCE(ea.mark, 0) ELSE 0 END) AS biology_mark")
            ->groupBy('ea.student_id', 's.student_name', 's.coaching_type')
            ->get();

        $physicsFirstMark   = $students->max(fn($s) => (float) $s->physics_mark) ?? 0;
        $chemistryFirstMark = $students->max(fn($s) => (float) $s->chemistry_mark) ?? 0;
        $botanyFirstMark    = $students->max(fn($s) => (float) $s->botany_mark) ?? 0;
        $zoologyFirstMark   = $students->max(fn($s) => (float) $s->zoology_mark) ?? 0;
        $biologyFirstMark   = $students->max(fn($s) => (float) $s->biology_mark) ?? 0;

        $overallFirstMark = $students->max(function ($s) {
            return $s->physics_mark + $s->chemistry_mark + $s->botany_mark + $s->zoology_mark + $s->biology_mark;
        }) ?? 0;

        $getRanges = fn($key) => collect($request->input($key, []))->filter(fn($m) => is_numeric($m))->map(fn($m) => (float) $m)->unique()->sortDesc()->values();

        $makeRangeReport = function ($ranges, $field, $total) use ($students) {
            return $ranges->map(function ($range) use ($students, $field, $total) {
                $count = $students->filter(function ($student) use ($range, $field) {
                    if ($field === 'overall') {
                        $mark = $student->physics_mark + $student->chemistry_mark + $student->botany_mark + $student->zoology_mark + $student->biology_mark;
                        return $mark >= $range;
                    }
                    return $student->{$field} >= $range;
                })->count();

                $rangeText = ($range == $total)  ? "{$range} / {$total}" : "{$range} AND ABOVE";

                return ['range' => $rangeText, 'count' => $count,];
            });
        };

        $physicsReport   = $makeRangeReport($getRanges('physics_range'), 'physics_mark', $physicsTotal);
        $chemistryReport = $makeRangeReport($getRanges('chemistry_range'), 'chemistry_mark', $chemistryTotal);
        $botanyReport    = $makeRangeReport($getRanges('botany_range'), 'botany_mark', $botanyTotal);
        $zoologyReport   = $makeRangeReport($getRanges('zoology_range'), 'zoology_mark', $zoologyTotal);
        $biologyReport   = $makeRangeReport($getRanges('biology_range'), 'biology_mark', $biologyTotal);
        $overallReport   = $makeRangeReport($getRanges('overall_range'), 'overall', $overallTotal);

        $pdf = Pdf::loadView('pdf.subjectrange', [
            'test_name'          => $test_name,
            'physicsFirstMark'   => $physicsFirstMark,
            'chemistryFirstMark' => $chemistryFirstMark,
            'botanyFirstMark'    => $botanyFirstMark,
            'zoologyFirstMark'   => $zoologyFirstMark,
            'biologyFirstMark'   => $biologyFirstMark,
            'physicsTotal'       => $physicsTotal,
            'chemistryTotal'     => $chemistryTotal,
            'botanyTotal'        => $botanyTotal,
            'zoologyTotal'       => $zoologyTotal,
            'biologyTotal'       => $biologyTotal,
            'physicsReport'      => $physicsReport,
            'chemistryReport'    => $chemistryReport,
            'botanyReport'       => $botanyReport,
            'zoologyReport'      => $zoologyReport,
            'biologyReport'      => $biologyReport,
            'overallFirstMark'   => $overallFirstMark,
            'overallTotal'       => $overallTotal,
            'overallReport'      => $overallReport,
        ]);

        $fileName = 'SubjectRangeReport_' . str_replace(['/', '\\', ' '], '_', $test_name) . '.pdf';
        return $pdf->download($fileName);
    }
    public function Dump_Report(Request $request)
    {
        $tests = Exam::where('academic_year', $this->academic_year)->when(auth()->user()->branch, function ($query) {
            $query->where('branch_id', 'like', '%' . auth()->user()->branch . '%');
        })->select('name')->distinct()->orderBy('name')->get();
        $branches = Branch::orderBy('name')->get();
        $branch_id = $request->input('branch_id');

        $test_name = $request->test_name ?? null;
        $test_ids = '';
        $results = collect();
        $subjects = [];
        $marks = collect();
        $totalMarks = 0;
        $allOffline = false;

        if ($test_name) {
            $exam = Exam::where('academic_year', $this->academic_year)->where('name', $test_name)->first();

            if ($exam) {
                $examCoachingType = ($exam->coaching_type ?? '');

                $allOffline = ($examCoachingType === 'OFFLINE');
                $subjects = array_values(array_filter(array_map('trim', explode(',', $exam->subject_name ?? ''))));
                $test_ids = Exam::where('academic_year', $this->academic_year)->where('name', $test_name)->pluck('testid')->implode(',');

                $results = DB::table('exam_answer as ea')->join('student as s', 's.student_id', '=', 'ea.student_id')
                    ->leftJoin('branch as b', 'b.id', '=', 's.campus')
                    ->where('ea.testname', $test_name)
                    ->where('ea.academic_year', $this->academic_year)
                    ->when($branch_id, function ($query) use ($branch_id) {
                        $query->where('s.campus', $branch_id);
                    })
                    ->select(
                        'ea.test_id',
                        'ea.student_id',
                        'ea.mode as stmode',
                        's.student_name',
                        's.gender',
                        's.coaching_type',
                        's.section',
                        's.batch',
                        DB::raw("SUBSTRING_INDEX(b.campus, ',', 1) as campus")
                    )
                    ->selectRaw('SUM(COALESCE(ea.mark, 0)) as mark')
                    ->groupBy('ea.test_id', 'ea.student_id', 'ea.mode', 's.student_name', 's.gender', 's.coaching_type', 's.section', 'b.campus', 's.batch')
                    ->orderByDesc('mark')
                    ->orderBy('s.student_name')
                    ->get();
                $testIdArray = array_filter(
                    array_map('trim', explode(',', $test_ids))
                );

                if (!empty($testIdArray)) {
                    $firstStudentId = $results->first()?->student_id;
                    if ($firstStudentId) {
                        $totalQuestions = DB::table('exam_answer')
                            ->where('academic_year', $this->academic_year)
                            ->where('testname', $test_name)
                            ->where('student_id', $firstStudentId)
                            ->count('mark');

                        $totalMarks = $totalQuestions * 4;
                    }

                    $marks = DB::table('exam_answer')->where('academic_year', $this->academic_year)->where('testname', $test_name)->select('student_id', 'subject')->selectRaw('SUM(mark = 4) as r')->selectRaw('SUM(mark = -1) as w')->selectRaw('SUM(mark = 0) as l')->selectRaw('SUM(mark) as tot')->groupBy('student_id', 'subject')->get()
                        ->keyBy(function ($row) {
                            return $row->student_id . '|' . strtoupper(trim($row->subject));
                        });
                }
            }
        }

        if ($request->wantsJson()) {
            $formattedResults = $results->map(function ($result, $index) use ($subjects, $marks) {
                $subjectMarks = [];
                foreach ($subjects as $subject) {
                    $key = $result->student_id . '|' . strtoupper(trim($subject));
                    $mark = $marks->get($key);
                    $subjectMarks[$subject] = [
                        'r' => (int) ($mark->r ?? 0),
                        'w' => (int) ($mark->w ?? 0),
                        'l' => (int) ($mark->l ?? 0),
                        'tot' => (int) ($mark->tot ?? 0),
                    ];
                }

                return [
                    's_no' => $index + 1,
                    'student_id' => $result->student_id,
                    'student_name' => $result->student_name,
                    'gender' => $result->gender,
                    'campus' => $result->campus,
                    'section' => $result->section,
                    'batch' => $result->batch,
                    'stmode' => $result->stmode,
                    'coaching_type' => $result->coaching_type,
                    'mark' => (int) $result->mark,
                    'subject_marks' => $subjectMarks,
                ];
            });

            return response()->json([
                'status' => true,
                'tests' => $tests->pluck('name')->filter()->values(),
                'test_name' => $test_name,
                'all_offline' => $allOffline,
                'total_marks' => $totalMarks,
                'subjects' => $subjects,
                'results' => $formattedResults,
            ]);
        }

        return view('exam.dump_report', compact('tests', 'test_name', 'test_ids', 'results', 'subjects', 'marks', 'totalMarks', 'allOffline', 'branches', 'branch_id'));
    }

    public function RoomAllocation(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $student = collect();
        if ($request->filled('hostel')) {
            $student = Student::where('hostel_id', $request->hostel)->where('academic_year', $this->academic_year)
                ->when($request->room != 'all' && $request->filled('room'), function ($q) use ($request) {
                    $q->where('room_no', $request->room);
                })
                ->when($request->filled('from_date') && $request->filled('to_date'), function ($q) use ($request) {
                    $q->whereBetween('allocation_date', [
                        $request->from_date,
                        $request->to_date
                    ]);
                })
                ->orderBy('allocation_date', 'asc')
                ->get();
        }
        return view('report.roomallocation', compact('hostels', 'room', 'student'));
    }

    public function InOutRegister(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $register = $request->room ? InOutRegister::where('hostel_id', $request->hostel)->when($request->room != 'all', fn($q) => $q->where('room_no', $request->room))->when(
            $request->filled('from_date'),
            function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->from_date);
            }
        )->when($request->filled('to_date'), function ($q) use ($request) {
            $q->whereDate('created_at', '<=', $request->to_date);
        })
            ->with('student')
            ->get() : collect();
        return view('report.inoutregister', compact('hostels', 'room', 'register'));
    }

    public function Sickroom(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $sickroom = $request->room
            ? SickRoomEntry::where('hostel_id', $request->hostel)
            ->when($request->room != 'all', fn($q) => $q->where('room_no', $request->room))
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('in_time', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('in_time', '<=', $request->to_date);
            })
            ->with('student')
            ->get()
            : collect();
        return view('report.sickroom', compact('hostels', 'room', 'sickroom'));
    }

    public function Medical(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $medical = $request->room
            ? Medical::where('hostel_id', $request->hostel)
            ->when($request->room != 'all', fn($q) => $q->where('room_no', $request->room))
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('in_time', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('in_time', '<=', $request->to_date);
            })
            ->with('student')
            ->get()
            : collect();
        return view('report.medical', compact('hostels', 'room', 'medical'));
    }

    public function HostelAttendance(Request $request)
    {
        $branches = Branch::all();
        $hostels = collect();
        $section = collect();
        $rooms = collect();
        $attendance = collect();

        $active_tab = $request->input('active_tab', 'section_tab');

        $selected_branch = ($active_tab == 'section_tab') ? $request->branch_id : $request->room_branch_id;
        if ($selected_branch) {
            $hostels = Hostel::where('branch_id', $selected_branch)->get();
        }

        if ($active_tab == 'section_tab') {
            if ($request->filled('hostel_id')) {
                $section = Student::where('hostel_id', $request->hostel_id)
                    ->where('hostel_dayscholar', 'HOSTEL')
                    ->where('academic_year', $this->academic_year)
                    ->distinct()
                    ->pluck('section');
            }

            if ($request->filled('from_date') && $request->filled('to_date') && $request->filled('hostel_id') && $request->filled('section')) {
                $attendance = HostelAttendance::with('student')
                    ->where('hostel_id', $request->hostel_id)
                    ->where('section', $request->section)
                    ->where('academic_year', $this->academic_year)
                    ->whereBetween('attendance_date', [$request->from_date, $request->to_date])
                    ->get()
                    ->groupBy(function ($item) {
                        return $item->student_id . '_' . $item->attendance_date;
                    });
            }
        }

        if ($active_tab == 'room_tab') {
            $room_hostel_id = $request->room_hostel_id;

            if ($room_hostel_id) {
                $rooms = Student::where('hostel_id', $room_hostel_id)
                    ->where('hostel_dayscholar', 'HOSTEL')
                    ->where('academic_year', $this->academic_year)
                    ->whereNotNull('room_no')
                    ->where('room_no', '!=', '')
                    ->distinct()
                    ->pluck('room_no');
            }

            if ($request->filled('from_date') && $request->filled('to_date') && $room_hostel_id && $request->filled('room_no')) {
                $studentIds = Student::where('hostel_id', $room_hostel_id)
                    ->where('room_no', $request->room_no)
                    ->where('hostel_dayscholar', 'HOSTEL')
                    ->where('academic_year', $this->academic_year)
                    ->pluck('student_id');

                $attendance = HostelAttendance::with('student')
                    ->whereIn('student_id', $studentIds)
                    ->whereBetween('attendance_date', [$request->from_date, $request->to_date])
                    ->where('academic_year', $this->academic_year)
                    ->get()
                    ->groupBy(function ($item) {
                        return $item->student_id . '_' . $item->attendance_date;
                    });
            }
        }

        if ($request->wantsJson() || $request->is('api/*')) {
            $records = [];
            foreach ($attendance as $key => $logs) {
                $student = $logs->first()?->student;
                $morning = $logs->firstWhere('timing', 'Morning');
                $evening = $logs->firstWhere('timing', 'Evening');
                $logDate = $logs->first()?->attendance_date;

                $records[] = [
                    'student_id' => $student?->student_id ?? ($logs->first()?->student_id ?? '-'),
                    'student_name' => $student?->student_name ?? '-',
                    'course' => $student?->course ?? '-',
                    'coaching_type' => $student?->coaching_type ?? '-',
                    'section' => $logs->first()?->section ?? '-',
                    'room_no' => $logs->first()?->room_no ?? '-',
                    'date' => $logDate ? \Carbon\Carbon::parse($logDate)->format('d-m-Y') : '',
                    'raw_date' => $logDate,
                    'morning' => $morning?->status ?? '-',
                    'evening' => $evening?->status ?? '-',
                ];
            }

            return response()->json([
                'status' => true,
                'branches' => $branches,
                'hostels' => $hostels,
                'sections' => $section,
                'rooms' => $rooms,
                'records' => $records,
                'active_tab' => $active_tab
            ], 200);
        }

        return view('report.hostelattendance', compact('branches', 'hostels', 'section', 'rooms', 'attendance', 'active_tab'));
    }
    public function HostelList(Request $request)
    {
        $branches = Branch::all();
        $hostels = collect();
        $sections = collect();
        $rooms = collect();

        if ($request->filled('branch') && $request->filled('hostel') && $request->input('active_tab') == 'section_tab') {
            $hostels = Hostel::where('branch_id', $request->branch)->get();

            $sections = Student::where('campus', $request->branch)
                ->where('hostel_id', $request->hostel)
                ->where('hostel_dayscholar', 'HOSTEL')
                ->where('academic_year', $this->academic_year)
                ->where('section', '!=', '')
                ->whereNotNull('section')
                ->distinct()
                ->orderByRaw(" CAST( SUBSTRING( section, LENGTH(REGEXP_SUBSTR(section, '^[^0-9]*')) + 1 ) AS UNSIGNED ) ASC ")
                ->pluck('section');
        }

        if ($request->filled('room_branch') && $request->filled('room_hostel') && $request->input('active_tab') == 'room_tab') {
            $room_branch = $request->room_branch;
            $room_hostel = $request->room_hostel;

            $rooms = Student::where('campus', $room_branch)
                ->where('hostel_id', $room_hostel)
                ->where('hostel_dayscholar', 'HOSTEL')
                ->where('academic_year', $this->academic_year)
                ->select('room_no', DB::raw('count(*) as total_students'))
                ->whereNotNull('room_no')
                ->where('room_no', '!=', '')
                ->groupBy('room_no')
                ->orderBy('room_no', 'asc')
                ->get();
        }

        if ($request->filled('branch') && $hostels->isEmpty()) {
            $hostels = Hostel::where('branch_id', $request->branch)->get();
        }

        $room_hostels = collect();
        if ($request->filled('room_branch')) {
            $room_hostels = Hostel::where('branch_id', $request->room_branch)->get();
        }

        return view('report.hostel_list', compact('branches', 'hostels', 'room_hostels', 'sections', 'rooms'));
    }
    public function downloadHostelSectionPdf(Request $request)
    {
        $request->validate([
            'branch' => 'required',
            'hostel' => 'required',
            'section' => 'required',
            'view' => 'required'
        ]);

        $hostelName = Hostel::find($request->hostel)?->name ?? 'Hostel';
        $branchname = Branch::find($request->branch)?->name ?? '';
        $section = $request->section;

        $students = Student::where('campus', $request->branch)
            ->where('hostel_id', $request->hostel)
            ->where('section', $section)
            ->where('hostel_dayscholar', 'HOSTEL')
            ->where('academic_year', $this->academic_year)
            ->get();

        $pdf = Pdf::loadView("pdf.$request->view", compact('students', 'branchname', 'section', 'hostelName'));
        return $pdf->download("$hostelName-$section-$request->view.pdf");
    }
    public function downloadHostelRoomPdf(Request $request)
    {
        $request->validate([
            'room_branch' => 'required',
            'room_hostel' => 'required',
            'room_no' => 'required',
            'view' => 'required'
        ]);

        $room = $request->room_no;
        $view = $request->view;
        $hostelName = Hostel::find($request->room_hostel)?->name ?? 'Hostel';


        $students = Student::where('campus', $request->room_branch)
            ->where('hostel_id', $request->room_hostel)
            ->where('room_no', $room)

            ->where('hostel_dayscholar', 'HOSTEL')
            ->where('academic_year', $this->academic_year)
            ->get();

        $pdf = Pdf::loadView("pdf.$view", compact('students', 'room', 'hostelName'));
        return $pdf->download("Room-$room-$view.pdf");
    }

    public function HostelCourier(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $hostel_courier = $request->room
            ? HostelCourier::where('hostel_id', $request->hostel)
            ->when($request->room != 'all', fn($q) => $q->where('room_no', $request->room))
            ->when($request->filled('from_date'), function ($q) use ($request) {
                $q->whereDate('datetime_arrival', '>=', $request->from_date);
            })
            ->when($request->filled('to_date'), function ($q) use ($request) {
                $q->whereDate('datetime_arrival', '<=', $request->to_date);
            })
            ->with('student')
            ->get()
            : collect();

        return view('report.hostelcourier', compact('hostels', 'room', 'hostel_courier'));
    }

    public function HostelRoomList(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();

        if ($request->view) {
            $hostels = Hostel::find($request->hostel)?->name;
            $students = Student::where('hostel_id', $request->hostel)->where('academic_year', $this->academic_year)->where('campus', $request->branch)->where('room_no', $request->room)->get();
            $branchname = $students->first()->branch->name ?? '';
            $pdf = Pdf::loadView("pdf.$request->view", compact('students', 'branchname', 'hostel'));
            return $pdf->download("$hostels-$request->room-$request->view.pdf");
        }

        return view('report.hostelroomlist', compact('hostels', 'room'));
    }

    public function HostelSectionList(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $section = $request->hostel ? Student::where('hostel_id', $request->hostel)->distinct()->pluck('section') : collect();

        if ($request->view) {
            $hostels = Hostel::find($request->hostel)?->name;
            $students = Student::where('hostel_id', $request->hostel)->where('academic_year', $this->academic_year)->where('campus', $request->branch)->where('section', $request->section)->get();
            $branchname = $students->first()->branch->name ?? '';
            $pdf = Pdf::loadView("pdf.$request->view", compact('students', 'branchname', 'hostels'));
            return $pdf->download("$hostels-$request->section-$request->view.pdf");
        }

        return view('report.hostelsectionlist', compact('hostels', 'section'));
    }

    public function HostelVacate(Request $request)
    {
        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : [];
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $vacate_log = collect();

        if ($request->room) {

            $vacate_log = DB::table('vacate_log')
                ->where('hostel_id', $request->hostel)
                ->when($request->room != 'all', function ($q) use ($request) {
                    $q->where('room_no', $request->room);
                })
                ->when($request->filled('from_date'), function ($q) use ($request) {
                    $q->whereDate('datetime', '>=', $request->from_date);
                })
                ->when($request->filled('to_date'), function ($q) use ($request) {
                    $q->whereDate('datetime', '<=', $request->to_date);
                })
                ->orderBy('datetime', 'desc')
                ->get();
        }
        return view('report.hostelvacate', compact('hostels', 'room', 'vacate_log'));
    }
    public function HostelVacancy(Request $request)
    {
        $branches = Branch::all();
        $hostels = $request->filled('branch') ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->filled('hostel') ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->orderBy('room_no')->pluck('room_no') : collect();

        $vacancy_log = collect();

        if ($request->filled('branch') && $request->filled('hostel')) {
            $occupiedCounts = Student::where('hostel_id', $request->hostel)
                ->when(auth()->user()->branch, fn($q) => $q->where('campus', auth()->user()->branch))
                ->whereNotNull('room_no')
                ->where('academic_year', $this->academic_year)
                ->where('room_no', '!=', '')
                ->groupBy('room_no')
                ->select('room_no', DB::raw('count(*) as count'))
                ->pluck('count', 'room_no')
                ->toArray();

            $roomsQuery = HostelRoom::where('hostel_id', $request->hostel);

            if ($request->filled('room') && $request->room !== 'all') {
                $roomsQuery->where('room_no', $request->room);
            }

            $roomsData = $roomsQuery->select(
                'room_no',
                DB::raw('MAX(cot_type) as cot_type'),
                DB::raw('MAX(no_of_cots) as no_of_cots')
            )
                ->groupBy('room_no', 'cot_type')
                ->orderByRaw('CAST(SUBSTRING(room_no, 3) AS UNSIGNED) ASC')
                ->get();

            $selectedHostel = Hostel::find($request->hostel);
            $hostelName = $selectedHostel ? $selectedHostel->name : '';

            $vacancy_log = $roomsData->map(function ($roomRecord) use ($occupiedCounts, $hostelName) {
                $roomNo = trim($roomRecord->room_no);
                $occupied = $occupiedCounts[$roomNo] ?? 0;
                $capacity = (int) $roomRecord->no_of_cots;
                $vacancy = max(0, $capacity - $occupied);

                return (object) [
                    'hostel_name' => $hostelName,
                    'room_no'     => $roomRecord->room_no,
                    'room_type'   => $roomRecord->cot_type ?? 'Standard',
                    'capacity'    => $capacity,
                    'occupied'    => $occupied,
                    'vacancy'     => $vacancy
                ];
            });
        }

        return view('report.hostelvacancy', compact('branches', 'hostels', 'room', 'vacancy_log'));
    }
    public function UserLoginReport(Request $request)
    {
        $branches = Branch::all();
        $students = collect();

        if (
            $request->filled('student_branch') || $request->filled('course') || $request->filled('hostel_dayscholar') ||
            $request->filled('coaching_type') || $request->filled('device') || $request->filled('status') ||
            $request->filled('from_date') || $request->filled('to_date') || $request->filled('student') || $request->filled('search')
        ) {

            $students = Student::leftJoin('user_logs', function ($join) {
                $join->on('student.student_id', '=', 'user_logs.user_id')
                    ->where('user_logs.role', 'Student');
            })
                ->leftJoin('branch', 'branch.id', '=', 'student.campus')
                ->where('student.academic_year', $this->academic_year)
                ->when(auth()->user()->branch, function ($q) {
                    $q->where('student.campus', auth()->user()->branch);
                })
                ->when($request->filled('student_branch'), function ($q) use ($request) {
                    $q->where('student.campus', $request->student_branch);
                })
                ->when($request->filled('course'), function ($q) use ($request) {
                    $q->where('student.course', $request->course);
                })
                ->when($request->filled('hostel_dayscholar'), function ($q) use ($request) {
                    $q->where('student.hostel_dayscholar', $request->hostel_dayscholar);
                })
                ->when($request->filled('coaching_type'), function ($q) use ($request) {
                    $q->where('student.coaching_type', $request->coaching_type);
                })
                ->when($request->filled('device'), function ($q) use ($request) {
                    $q->where('user_logs.device', $request->device);
                })
                ->when($request->filled('status'), function ($q) use ($request) {
                    if ($request->status === 'login successful') {
                        $q->where('user_logs.action', 'login successful');
                    } elseif ($request->status === 'logout successful') {
                        $q->where('user_logs.action', 'logout successful');
                    } elseif ($request->status === 'not_accessed') {
                        $q->whereNull('user_logs.user_id');
                    }
                })
                ->when($request->filled('from_date'), function ($q) use ($request) {
                    $q->where('user_logs.created_at', '>=', $request->from_date);
                })
                ->when($request->filled('to_date'), function ($q) use ($request) {
                    $q->where('user_logs.created_at', '<=', $request->to_date);
                })
                ->when($request->filled('student'), function ($q) use ($request) {
                    $q->where('user_logs.user_id', $request->student);
                })
                ->when($request->filled('search'), function ($q) use ($request) {
                    $search = $request->search;
                    $q->where(function ($subQuery) use ($search) {
                        $subQuery->where('student.student_id', 'LIKE', "%{$search}%")
                            ->orWhere('student.student_name', 'LIKE', "%{$search}%")
                            ->orWhere('student.user_name', 'LIKE', "%{$search}%");
                    });
                })
                ->select('student.student_id', 'student.student_name', 'branch.campus as campus', 'student.course', 'student.section', 'student.hostel_dayscholar', 'student.coaching_type', 'student.father_ph_no', 'student.mother_ph_no', 'user_logs.action', 'user_logs.device', 'user_logs.created_at as login_time')
                ->orderByDesc('user_logs.created_at')
                ->get();
        }

        $adminLogs = collect();
        if ($request->filled('admin_user') || $request->filled('admin_branch') || $request->filled('admin_from_date') || $request->filled('admin_to_date')) {
            $adminLogs = DB::table('user_logs')
                ->leftJoin('users', 'users.id', '=', 'user_logs.user_id')
                ->leftJoin('branch', 'branch.id', '=', 'users.branch')
                ->whereIn('user_logs.role', ['Admin', 'admin', 'Branch Admin'])
                ->when($request->filled('admin_user'), function ($q) use ($request) {
                    $q->where('user_logs.user_id', $request->admin_user);
                })
                ->when($request->filled('admin_branch'), function ($q) use ($request) {
                    $q->where('users.branch', $request->admin_branch);
                })
                ->when($request->filled('admin_from_date'), function ($q) use ($request) {
                    $q->where('user_logs.created_at', '>=', $request->admin_from_date);
                })
                ->when($request->filled('admin_to_date'), function ($q) use ($request) {
                    $q->where('user_logs.created_at', '<=', $request->admin_to_date);
                })
                ->select('user_logs.*', 'users.username as user_name', 'branch.name as user_branch')
                ->orderByDesc('user_logs.created_at')
                ->get();
        }

        $totalStudents = Student::where('academic_year', $this->academic_year)
            ->when(auth()->user()->branch, function ($q) {
                $q->where('campus', auth()->user()->branch);
            })
            ->when($request->filled('student_branch'), function ($q) use ($request) {
                $q->where('campus', $request->student_branch);
            })
            ->count();

        $studentTodayStats = DB::table('user_logs')
            ->join('student', 'student.student_id', '=', 'user_logs.user_id')
            ->where('user_logs.role', 'Student')
            ->where('user_logs.action', 'login successful')
            ->whereDate('user_logs.created_at', today())
            ->where('student.academic_year', $this->academic_year)
            ->when(auth()->user()->branch, function ($q) {
                $q->where('student.campus', auth()->user()->branch);
            })
            ->when($request->filled('student_branch'), function ($q) use ($request) {
                $q->where('student.campus', $request->student_branch);
            })
            ->selectRaw("COUNT(DISTINCT user_logs.user_id) as todayLogin")
            ->selectRaw("COUNT(DISTINCT CASE WHEN LOWER(user_logs.device) = 'web' THEN user_logs.user_id END) as webLogin")
            ->selectRaw("COUNT(DISTINCT CASE WHEN LOWER(user_logs.device) = 'android' THEN user_logs.user_id END) as androidLogin")
            ->selectRaw("COUNT(DISTINCT CASE WHEN LOWER(user_logs.device) = 'ios' THEN user_logs.user_id END) as iosLogin")
            ->first();

        $todayLogin   = $studentTodayStats->todayLogin ?? 0;
        $webLogin     = $studentTodayStats->webLogin ?? 0;
        $androidLogin = $studentTodayStats->androidLogin ?? 0;
        $iosLogin     = $studentTodayStats->iosLogin ?? 0;

        $adminbranchtotal = DB::table('users')->whereIn('type', ['Admin', 'Branch Admin'])->count();

        $adminTodayStats = DB::table('user_logs')
            ->whereIn('role', ['Admin', 'admin', 'Branch Admin'])
            ->where('action', 'login successful')
            ->whereDate('created_at', today())
            ->selectRaw("COUNT(*) as adminTodayLogin")
            ->selectRaw("COUNT(CASE WHEN LOWER(device) = 'web' THEN 1 END) as webAdminTodayLogin")
            ->selectRaw("COUNT(CASE WHEN LOWER(device) IN ('android', 'andriod') THEN 1 END) as andriodadmin")
            ->selectRaw("COUNT(CASE WHEN LOWER(device) = 'ios' THEN 1 END) as iosadmin")
            ->first();

        $adminTodayLogin    = $adminTodayStats->adminTodayLogin ?? 0;
        $webAdminTodayLogin = $adminTodayStats->webAdminTodayLogin ?? 0;
        $andriodadmin       = $adminTodayStats->andriodadmin ?? 0;
        $iosadmin           = $adminTodayStats->iosadmin ?? 0;

        $courses = Student::where('academic_year', $this->academic_year)
            ->when(auth()->user()->branch, function ($q) {
                $q->where('campus', auth()->user()->branch);
            })
            ->when($request->filled('student_branch'), function ($q) use ($request) {
                $q->where('campus', $request->student_branch);
            })
            ->distinct()
            ->orderBy('course')
            ->pluck('course');

        $hosteldayscolor = Student::where('academic_year', $this->academic_year)
            ->when(auth()->user()->branch, function ($q) {
                $q->where('campus', auth()->user()->branch);
            })
            ->when($request->filled('student_branch'), function ($q) use ($request) {
                $q->where('campus', $request->student_branch);
            })
            ->when($request->filled('course'), function ($q) use ($request) {
                $q->where('course', $request->course);
            })
            ->whereNotNull('hostel_dayscholar')
            ->whereRaw("TRIM(hostel_dayscholar) != ''")
            ->distinct()
            ->orderBy('hostel_dayscholar')
            ->pluck('hostel_dayscholar');

        $coaching_type = Student::where('academic_year', $this->academic_year)
            ->select('coaching_type')
            ->distinct()
            ->get();


        $userLogSub = DB::table('user_logs')
            ->where('role', 'Student')
            ->select('user_id')
            ->selectRaw("MAX(CASE WHEN action = 'login successful' AND LOWER(device) = 'web' THEN 1 ELSE 0 END) as has_web")
            ->selectRaw("MAX(CASE WHEN action = 'login successful' AND LOWER(device) = 'android' THEN 1 ELSE 0 END) as has_android")
            ->selectRaw("MAX(CASE WHEN action = 'login successful' AND LOWER(device) = 'ios' THEN 1 ELSE 0 END) as has_ios")
            ->groupBy('user_id');

        $summary = DB::table('student')
            ->leftJoin('branch', 'branch.id', '=', 'student.campus')
            ->leftJoinSub($userLogSub, 'ul', function ($join) {
                $join->on('student.student_id', '=', 'ul.user_id');
            })
            ->where('student.academic_year', $this->academic_year)
            ->whereNull('student.deleted_at')
            ->when($request->filled('summary_branch'), function ($q) use ($request) {
                $q->where('student.campus', $request->summary_branch);
            })
            ->when($request->filled('summary_course'), function ($q) use ($request) {
                $q->where('student.course', $request->summary_course);
            })
            ->when($request->filled('summary_hostel_dayscholar'), function ($q) use ($request) {
                $q->where('student.hostel_dayscholar', $request->summary_hostel_dayscholar);
            })
            ->when($request->filled('summary_coaching_type'), function ($q) use ($request) {
                $q->where('student.coaching_type', $request->summary_coaching_type);
            })
            ->when(auth()->user()->branch, function ($q) {
                $q->where('student.campus', auth()->user()->branch);
            })
            ->when($request->filled('branch'), function ($q) use ($request) {
                $q->where('student.campus', $request->branch);
            })
            ->select('student.campus', 'branch.name as branch_name')
            ->selectRaw('COUNT(student.student_id) as total_students')
            ->selectRaw('COALESCE(SUM(ul.has_web), 0) as web')
            ->selectRaw('COALESCE(SUM(ul.has_android), 0) as android')
            ->selectRaw('COALESCE(SUM(ul.has_ios), 0) as ios')
            ->selectRaw('COUNT(CASE WHEN ul.user_id IS NULL THEN 1 END) as not_accessed')
            ->groupBy('student.campus', 'branch.name')
            ->orderBy('branch.name')
            ->get();

        return view('report.userloginreport', compact('students', 'branches', 'courses', 'coaching_type', 'hosteldayscolor', 'totalStudents', 'todayLogin', 'webLogin', 'androidLogin', 'iosLogin', 'adminLogs', 'adminbranchtotal', 'adminTodayLogin', 'webAdminTodayLogin', 'andriodadmin', 'iosadmin', 'summary'));
    }
    public function individualStudentReport(Request $request)
    {
        $isApi = $request->is('api/*') || $request->wantsJson();

        // API: GET students list (with search support)
        if ($isApi && $request->isMethod('get') && !$request->filled('student_id')) {
            $query = Student::select('student_id', 'student_name', 'course', 'campus', 'section')
                ->where('academic_year', $this->academic_year ?? AcademicYear::where('active', 1)->value('academic_year'))
                ->when(auth()->user() && auth()->user()->branch, fn($q) => $q->where('campus', auth()->user()->branch))
                ->when($request->filled('search'), function ($q) use ($request) {
                    $s = $request->search;
                    $q->where(function ($qq) use ($s) {
                        $qq->where('student_id', 'like', "%{$s}%")
                            ->orWhere('student_name', 'like', "%{$s}%");
                    });
                })
                ->orderBy('student_name')
                ->limit($request->input('limit', 50))
                ->get();
            return response()->json(['status' => true, 'students' => $query], 200);
        }
        $user = auth()->user();

        $students = Student::select('student_id', 'student_name')
            ->where('academic_year', $this->academic_year)
            ->when(
                $user && strtolower(trim($user->type ?? '')) !== 'admin',
                function ($q) use ($user) {
                    $branchIds = array_filter(explode(',', $user->branch_ids ?? ''));
                    if (empty($branchIds) && $user->branch) {
                        $branchIds = [$user->branch];
                    }
                    $q->whereIn('campus', $branchIds);
                }
            )
            ->orderBy('student_name')
            ->get();

        if ($request->isMethod('post')) {
            $student = Student::with('branch')->where('student_id', $request->student_id)->first();
            if (!$student) {
                if ($isApi) {
                    return response()->json(['status' => false, 'message' => 'Student not found'], 404);
                }
                return back()->with('error', 'Student not found');
            }
            $allExams = ExamSubjectReport::select(
                'category',
                'subject',
                'exdate'
            )
                ->where('stuid', $student->student_id)
                ->groupBy('category', 'subject', 'exdate', 'sec')
                ->get()
                ->sortBy(function ($exam) {

                    $category = $exam->category;

                    // Main category order
                    if (str_starts_with($category, 'CUMULATIVE TEST')) {
                        $groupOrder = 1;
                    } elseif (str_starts_with($category, 'GRAND TEST')) {
                        $groupOrder = 2;
                    } elseif (str_starts_with($category, 'WEEKEND TEST')) {
                        $groupOrder = 3;
                    } elseif (str_starts_with($category, 'UNIT TEST')) {
                        $groupOrder = 4;
                    } else {
                        $groupOrder = 99;
                    }

                    // Subject order
                    if (str_contains($category, 'PHY')) {
                        $subjectOrder = 1;
                    } elseif (str_contains($category, 'CHE')) {
                        $subjectOrder = 2;
                    } elseif (str_contains($category, 'BOT')) {
                        $subjectOrder = 3;
                    } elseif (str_contains($category, 'ZOO')) {
                        $subjectOrder = 4;
                    } elseif (str_contains($category, 'BIO')) {
                        $subjectOrder = 5;
                    } else {
                        $subjectOrder = 0;
                    }

                    // Plain CUMULATIVE TEST first
                    if ($category === 'CUMULATIVE TEST') {
                        $subjectOrder = 0;
                    }
                    $date = \Carbon\Carbon::createFromFormat('d-m-Y', $exam->exdate);
                    return [($groupOrder * 100) + $subjectOrder, $date->timestamp];
                })
                ->values();

            $marks = ExamSubjectReport::where('stuid', $request->student_id)->get();

            $report = collect();

            foreach ($allExams as $exam) {
                $mark = $marks->firstWhere('subject', $exam->subject);

                $subjectFields = ['phy', 'che', 'bot', 'zoo', 'bio'];
                $subjectData = [];

                foreach ($subjectFields as $key) {
                    $subjectData[$key . '_r'] = $mark->{$key . '_r'} ?? 0;
                    $subjectData[$key . '_w'] = $mark->{$key . '_w'} ?? 0;
                    $subjectData[$key . '_l'] = $mark->{$key . '_l'} ?? 0;
                }

                $data = [
                    'category' => $exam->category,
                    'subject'  => $exam->subject,
                    'exdate'   => $exam->exdate,
                    'phy_tot' => $mark->phy_tot ?? null,
                    'che_tot' => $mark->che_tot ?? null,
                    'bot_tot' => $mark->bot_tot ?? null,
                    'zoo_tot' => $mark->zoo_tot ?? null,
                    'bio_tot' => $mark->bio_tot ?? null,
                    'nettot'  => $mark->nettot ?? null,
                    'totmark' => $mark->totmark ?? 0,
                ];

                $data = array_merge($data, $subjectData);

                $report->push((object) $data);
            }

            $avgNonZero = function ($collection, $field) {
                $values = $collection->pluck($field)->filter(fn($v) => $v !== null && (float) $v > 0);
                return $values->count() > 0 ? round($values->avg()) : 0;
            };

            // 1. Category-wise average (Har table ke neeche yeh use karein)
            $categoryAverages = $report->groupBy('category')->map(function ($items) use ($avgNonZero) {
                return [
                    'phy'   => $avgNonZero($items, 'phy_tot'),
                    'che'   => $avgNonZero($items, 'che_tot'),
                    'bot'   => $avgNonZero($items, 'bot_tot'),
                    'zoo'   => $avgNonZero($items, 'zoo_tot'),
                    'bio'   => $avgNonZero($items, 'bio_tot'),
                    'total' => $avgNonZero($items, 'nettot'),
                ];
            });

            // 2. Overall average (Agar kahin overall summary dikhani ho)
            $average = [
                'phy'   => $avgNonZero($report, 'phy_tot'),
                'che'   => $avgNonZero($report, 'che_tot'),
                'bot'   => $avgNonZero($report, 'bot_tot'),
                'zoo'   => $avgNonZero($report, 'zoo_tot'),
                'bio'   => $avgNonZero($report, 'bio_tot'),
                'total' => $avgNonZero($report, 'nettot'),
            ];

            if ($isApi) {
                // JSON preview for app: ?preview=1 or format=json
                if ($request->input('preview') == '1' || $request->input('format') == 'json' || $request->wantsJson()) {
                    // If explicitly asking for pdf download via ?download=pdf, fall through to pdf
                    if ($request->input('download') !== 'pdf') {
                        return response()->json([
                            'status' => true,
                            'student' => $student,
                            'report' => $report,
                            'average' => $average,
                            'category_averages' => $categoryAverages,
                            'marks_count' => $marks->count(),
                        ], 200);
                    }
                }
                // PDF binary for app download
                $pdf = PDF::loadView('pdf.individualstudentreport', compact('student', 'marks', 'average', 'report'));
                $output = $pdf->output();
                return response($output, 200, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="' . $student->student_id . '_IndividualStudentReport.pdf"',
                ]);
            }

            $pdf = PDF::loadView('pdf.individualstudentreport', compact('student', 'marks', 'average', 'report'));

            return $pdf->download($student->student_id . '_IndividualStudentReport.pdf');
        }
        if ($isApi) {
            return response()->json(['status' => true, 'students' => $students], 200);
        }
        return view('report.individualstudent', compact('students'));
    }
    public function StudentExpense(Request $request)
    {
        $branches = Branch::orderBy('name')->get();

        $hostels = $request->branch ? Hostel::where('branch_id', $request->branch)->get() : collect();
        $room = $request->hostel ? HostelRoom::where('hostel_id', $request->hostel)->distinct()->pluck('room_no') : collect();
        $students = Student::where('academic_year', $this->academic_year)->where('hostel_dayscholar', 'HOSTEL')
            ->when($request->branch, function ($query) use ($request) {
                $query->where('campus', $request->branch);
            })
            ->when($request->hostel, function ($query) use ($request) {
                $query->where('hostel_id', $request->hostel);
            })
            ->when($request->room && $request->room != 'all', function ($query) use ($request) {
                $query->where('room_no', $request->room);
            })
            ->when($request->student_id, function ($query) use ($request) {
                $query->where('student_id', $request->student_id);
            })
            ->orderBy('student_name')
            ->get();


        $phoneCardExpenses = PhoneCard::select('student_id', DB::raw('SUM(expense) as phone_card_total'))
            ->when($request->from_date, function ($query) use ($request) {
                $query->whereDate('phone_date', '>=', $request->from_date);
            })
            ->when($request->to_date, function ($query) use ($request) {
                $query->whereDate('phone_date', '<=', $request->to_date);
            })
            ->groupBy('student_id')
            ->pluck('phone_card_total', 'student_id');


        $sickRoomExpenses = SickRoomEntry::select('student_id', DB::raw('SUM(expense) as sick_room_total'))
            ->when($request->from_date, function ($query) use ($request) {
                $query->whereDate('in_time', '>=', $request->from_date);
            })
            ->when($request->to_date, function ($query) use ($request) {
                $query->whereDate('in_time', '<=', $request->to_date);
            })
            ->groupBy('student_id')
            ->pluck('sick_room_total', 'student_id');

        $expenseData = [];

        foreach ($students as $student) {
            $phoneCardTotal = $phoneCardExpenses[$student->student_id] ?? 0;
            $sickRoomTotal = $sickRoomExpenses[$student->student_id] ?? 0;
            $expenseData[$student->student_id] = [
                'phone_card_total' => $phoneCardTotal,
                'sick_room_total' => $sickRoomTotal,
                'total_expense' => $phoneCardTotal + $sickRoomTotal,
            ];
        }
        if ($request->filled('from_date') || $request->filled('to_date')) {
            $students = $students->filter(function ($student) use ($expenseData) {
                $expense = $expenseData[$student->student_id] ?? null;
                if (!$expense) {
                    return false;
                }
                return $expense['phone_card_total'] || $expense['sick_room_total'];
            })->values();
        }
        return view('report.studentexpance', compact('branches', 'hostels', 'room', 'students', 'expenseData'));
    }

    public function studentReport(Request $request)
    {
        if ($request->isMethod('get') && !$request->ajax()) {
            $branches = Branch::all();
            return view('report.studentreport', compact('branches'));
        }

        if ($request->ajax()) {
            if ($request->has('branch') && !$request->has('course')) {
                $courses = Student::where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch)
                    ->whereNotNull('course')
                    ->where('course', '!=', '')
                    ->distinct()
                    ->orderBy('course')
                    ->pluck('course');

                return response()->json($courses);
            }

            if ($request->has('branch') && $request->has('course') && !$request->has('section')) {
                $sections = Student::where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch)
                    ->where('course', $request->course)
                    ->whereNotNull('section')
                    ->where('section', '!=', '')
                    ->distinct()
                    ->orderBy('section')
                    ->pluck('section');

                return response()->json($sections);
            }

            if ($request->has('branch') && $request->has('course') && $request->has('section') && !$request->has('coaching_type')) {
                $coachingTypes = Student::where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch)
                    ->where('course', $request->course)
                    ->where('section', $request->section)
                    ->where('coaching_type', '!=', '')
                    ->distinct()
                    ->orderBy('coaching_type')
                    ->pluck('coaching_type');

                return response()->json($coachingTypes);
            }

            if ($request->has('branch') && $request->has('course') && $request->has('section') && $request->has('coaching_type')) {
                $students = Student::where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch)
                    ->where('course', $request->course)
                    ->where('section', $request->section)
                    ->where('coaching_type', $request->coaching_type)
                    ->select('student_id', 'student_name')
                    ->orderBy('student_name')
                    ->get();

                return response()->json($students);
            }
        }

        if ($request->student_id === 'all') {
            $students = Student::with('branch')
                ->where('academic_year', $this->academic_year)
                ->where('campus', $request->branch)
                ->where('course', $request->course)
                ->where('section', $request->section)
                ->where('coaching_type', $request->coaching_type)
                ->orderBy('student_name')
                ->get();
        } else {
            $student = Student::with('branch')
                ->where('student_id', $request->student_id)
                ->first();

            if (!$student) {
                return back()->with('error', 'Student not found');
            }

            $students = collect([$student]);
        }

        if ($students->isEmpty()) {
            return back()->with('error', 'No students found');
        }

        $reports = [];

        $allExamRows = DB::table('examsubjectreport')
            ->join('student', 'student.student_id', '=', 'examsubjectreport.stuid')
            ->where('student.academic_year', $this->academic_year)
            ->where('student.campus', $request->branch)
            ->where('student.course', $request->course)
            ->where('student.section', $request->section)
            ->where('student.coaching_type', $request->coaching_type)
            ->where('examsubjectreport.batch', function ($query) use ($request) {
                $query->select('batch')
                    ->from('student')
                    ->where('academic_year', $this->academic_year)
                    ->where('campus', $request->branch)
                    ->where('course', $request->course)
                    ->where('section', $request->section)
                    ->where('coaching_type', $request->coaching_type)
                    ->limit(1);
            })
            ->select(
                'examsubjectreport.testid',
                'examsubjectreport.category',
                'examsubjectreport.subject',
                'examsubjectreport.exdate',
                'examsubjectreport.batch'
            )
            ->distinct()
            ->orderBy('examsubjectreport.exdate')
            ->get();

        $fromDate = $request->filled('from_date') ? Carbon::parse($request->from_date)->startOfDay() : null;
        $toDate = $request->filled('to_date') ? Carbon::parse($request->to_date)->endOfDay() : null;

        $allExamRows = $allExamRows
            ->filter(function ($row) use ($fromDate, $toDate) {
                if (!$fromDate && !$toDate) {
                    return true;
                }
                $examDate = $this->parseDate($row->exdate ?? null);
                if (!$examDate) {
                    return false;
                }
                if ($fromDate && $examDate->lt($fromDate)) {
                    return false;
                }
                if ($toDate && $examDate->gt($toDate)) {
                    return false;
                }
                return true;
            })->values();

        foreach ($students as $student) {
            $studentRows = DB::table('examsubjectreport')
                ->where('stuid', $student->student_id)
                ->where('batch', $student->batch)
                ->get()
                ->map(function ($row) {
                    $row = $this->normalizeRow($row);
                    $row->_is_absent_exam = false;
                    return $row;
                })
                ->keyBy('subject');

            $rows = $allExamRows->map(function ($exam) use ($studentRows) {
                if ($studentRows->has($exam->subject)) {
                    return $studentRows->get($exam->subject);
                }

                $row = new \stdClass();
                $row->testid = $exam->testid;
                $row->category = $exam->category;
                $row->subject = $exam->subject;
                $row->exdate = $exam->exdate;
                $row->_is_absent_exam = true;

                foreach (['phy', 'che', 'bot', 'zoo', 'bio'] as $key) {
                    $row->{$key . '_r'} = 0;
                    $row->{$key . '_w'} = 0;
                    $row->{$key . '_l'} = 0;
                    $row->{$key . '_tot'} = null;
                }
                if (str_contains(strtoupper($row->category), 'GRAND')) {
                    $row->phy_tot = 'AB';
                    $row->che_tot = 'AB';
                    $row->bot_tot = 'AB';
                    $row->zoo_tot = null;
                    $row->bio_tot = null;
                }
                $row->nettot = null;
                return $row;
            });

            $rows = $rows->map(fn($row) => $this->normalizeRow($row));

            $subjectMaxMarks = [];
            $firstStudentRow = $studentRows->first();

            if ($firstStudentRow) {
                $subjectKeys = $this->detectSubjectKeys($firstStudentRow);

                foreach ($subjectKeys as $key => $label) {
                    $maxQuestions = $studentRows->max(function ($row) use ($key) {
                        $r = (int) ($row->{$key . '_r'} ?? 0);
                        $w = (int) ($row->{$key . '_w'} ?? 0);
                        $l = (int) ($row->{$key . '_l'} ?? 0);

                        return $r + $w + $l;
                    });

                    $subjectMaxMarks[$key] = [
                        'label' => $label,
                        'mark'  => $maxQuestions * 4,
                    ];
                }
            }
            $studentReport = $rows->isNotEmpty() ? $this->buildDynamicReport($rows, $subjectMaxMarks, $request->section) : collect();

            $reports[] = [
                'student' => $student,
                'marks' => $rows,
                'report' => $studentReport,
                'subjects' => [
                    'phy' => 'Phy',
                    'che' => 'Che',
                    'bot' => 'Bot',
                    'zoo' => 'Zoo',
                    'bio' => 'Bio',
                ],
                'max_marks' => $subjectMaxMarks,
                'weeklySummaries' => [],
            ];
        }

        if (empty($reports)) {
            return back()->with('error', 'No students found');
        }
        $pdf = PDF::loadView('pdf.studentreport', compact('reports'));
        return $pdf->stream('studentReport.pdf');
    }

    private function normalizeRow($row)
    {
        $category = trim($row->category ?? '');
        $subject = trim($row->subject ?? '');

        $categorySubject = null;

        if (preg_match('/\(([^()]*)\)\s*$/', $category, $m)) {
            $categorySubject = strtoupper(trim($m[1]));
        }

        $baseCategory = $categorySubject
            ? trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $category))
            : $category;

        $examName = preg_replace('/\s*-\s*\d{1,2}[.\/-]\d{1,2}[.\/-]\d{4}\s*$/', '', $subject);
        $examName = trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $examName));

        if ($examName === '') {
            $examName = $baseCategory;
        }

        $examNumber = null;

        if (preg_match('/-\s*(\d+)\s*$/', $examName, $m)) {
            $examNumber = (int) $m[1];
        }

        $row->parsed_date = $this->parseDate($row->exdate ?? null);

        $row->_base_category = $baseCategory;
        $row->_category_subject = $categorySubject;
        $row->_exam_name = $examName;
        $row->_exam_number = $examNumber;
        $row->_is_numbered = ($examNumber !== null);

        if ($examNumber !== null) {

            // CUMULATIVE category with subject group
            if (
                str_contains(strtoupper($baseCategory), 'CUMULATIVE') &&
                $categorySubject !== null
            ) {
                $row->_pta_group_key =
                    $baseCategory . '|' . $categorySubject . '|' . $examNumber;
            } else {
                // WEEKEND / GRAND / normal numbered exams
                $row->_pta_group_key =
                    $baseCategory . '|' . $examNumber;
            }
        } elseif (
            str_contains(strtoupper($baseCategory), 'CUMULATIVE') &&
            $categorySubject !== null
        ) {

            $dateKey = $row->parsed_date
                ? $row->parsed_date->format('Y-m-d')
                : trim((string) $row->exdate);

            $row->_pta_group_key =
                $baseCategory . '|' . $categorySubject . '|' . $dateKey;
        } else {

            $row->_pta_group_key =
                $baseCategory . '|' . $examName;
        }

        return $row;
    }

    private function buildDynamicReport($rows, $subjectMaxMarks = [], $section = null, $average = [])
    {
        $groups = $rows->groupBy(function ($row) {
            $baseCategory = trim($row->_base_category ?? '');
            $categorySubject = strtoupper(trim($row->_category_subject ?? ''));

            if (str_contains(strtoupper($baseCategory), 'CUMULATIVE') && $categorySubject !== '') {
                return $baseCategory . '|' . $categorySubject;
            }

            return $baseCategory;
        });
        $groups = $groups->sortBy(function ($categoryRows, $categoryName) {
            $categoryUpper = strtoupper(trim($categoryName));
            $categorySubject = strtoupper(trim($categoryRows->first()->_category_subject ?? ''));
            if (str_contains($categoryUpper, 'WEEKEND')) {
                return 1;
            }
            if (
                str_contains($categoryUpper, 'CUMULATIVE') &&
                $categorySubject === 'PHY/ZOO'
            ) {
                return 2;
            }
            if (
                str_contains($categoryUpper, 'CUMULATIVE') &&
                $categorySubject === 'CHE/BOT'
            ) {
                return 3;
            }
            if (str_contains($categoryUpper, 'GRAND')) {
                return 4;
            }
            return 5;
        });

        $report = collect();

        foreach ($groups as $categoryName => $categoryRows) {
            $categoryRows = $categoryRows
                ->sortBy(fn($r) => $r->parsed_date ? $r->parsed_date->timestamp : PHP_INT_MAX)
                ->values();

            $categoryMaxMarks = [];
            $subjectLabels = [
                'phy' => 'PHYSICS',
                'che' => 'CHEMISTRY',
                'bot' => 'BOTANY',
                'zoo' => 'ZOOLOGY',
                'bio' => 'BIOLOGY',
            ];

            foreach ($subjectLabels as $key => $label) {
                $maxQuestions = $categoryRows->max(function ($row) use ($key) {
                    $r = (int) ($row->{$key . '_r'} ?? 0);
                    $w = (int) ($row->{$key . '_w'} ?? 0);
                    $l = (int) ($row->{$key . '_l'} ?? 0);

                    return $r + $w + $l;
                });

                $categoryMaxMarks[$key] = [
                    'label' => $label,
                    'mark'  => $maxQuestions * 4,
                ];
            }

            $categoryUpper = strtoupper(trim($categoryName));

            if (str_contains($categoryUpper, 'WEEKEND')) {
                $type = 'numbered';
                $data = $this->buildMergedReport($categoryRows, '_pta_group_key', false, $section, true);
            } elseif (str_contains($categoryUpper, 'CUMULATIVE')) {
                $type = 'simple';
                $data = $this->buildMergedReport($categoryRows, '_pta_group_key', true, $section, false);
            } elseif (str_contains($categoryUpper, 'GRAND')) {
                $type = 'simple';
                $data = $this->buildMergedReport($categoryRows, '_pta_group_key', true, $section, false);
            } else {
                $type = 'simple';
                $data = $this->buildMergedReport($categoryRows, '_pta_group_key', true, $section, false);
            }

            $averages = [];

            foreach ($subjectLabels as $key => $label) {
                $values = $categoryRows
                    ->filter(function ($row) use ($key) {
                        $r = (int) ($row->{$key . '_r'} ?? 0);
                        $w = (int) ($row->{$key . '_w'} ?? 0);
                        $l = (int) ($row->{$key . '_l'} ?? 0);

                        return ($r + $w + $l) > 0 && is_numeric($row->{$key . '_tot'} ?? null);
                    })
                    ->pluck($key . '_tot');

                $averages[$label] = $values->isNotEmpty() ? round($values->avg()) : null;
            }

            $totalValues = $categoryRows
                ->pluck('nettot')
                ->filter(fn($value) => is_numeric($value));

            $averages['total'] = $totalValues->isNotEmpty() ? round($totalValues->avg()) : null;


            $totalMax = 0;

            foreach ($categoryMaxMarks as $maxData) {
                if (is_array($maxData) && isset($maxData['mark']) && $maxData['mark'] > 0) {
                    $totalMax += (int) $maxData['mark'];
                }
            }



            $average180 = [];

            if (str_contains($categoryUpper, 'WEEKEND')) {

                foreach (
                    [
                        'PHYSICS',
                        'CHEMISTRY',
                        'BOTANY',
                        'ZOOLOGY'
                    ] as $label
                ) {

                    $subjectAverage = $averages[$label] ?? null;

                    if ($subjectAverage === null) {
                        continue;
                    }

                    $maxMark = 0;

                    foreach ($categoryMaxMarks as $maxData) {

                        if (
                            is_array($maxData) &&
                            isset($maxData['label']) &&
                            strtoupper(trim($maxData['label'])) === $label
                        ) {
                            $maxMark = (float) ($maxData['mark'] ?? 0);
                            break;
                        }
                    }

                    if ($maxMark > 0) {

                        $average180[$label] = round(
                            ($subjectAverage / $maxMark) * 180,
                            2
                        );
                    }
                }
            } elseif (str_contains($categoryUpper, 'CUMULATIVE')) {

                $totalAverage = $averages['total'] ?? null;

                if ($totalAverage !== null && $totalMax > 0) {

                    $average180['TOTAL'] = round(
                        ($totalAverage / $totalMax) * 180,
                        2
                    );
                }
            } elseif (str_contains($categoryUpper, 'GRAND')) {

                $totalAverage = $averages['total'] ?? null;

                if ($totalAverage !== null && $totalMax > 0) {

                    $average180['TOTAL'] = round(
                        ($totalAverage / $totalMax) * 180,
                        2
                    );
                }
            }


            $displayCategory = $categoryName;


            if (str_contains($categoryName, '|')) {
                [$baseCategory, $subjectGroup] = explode('|', $categoryName, 2);
                $subjectGroup = strtoupper(trim($subjectGroup));

                if ($subjectGroup === 'PHY/ZOO') {
                    $displayCategory = 'CUMULATIVE TEST (PHY/ZOO) MARKS';
                } elseif ($subjectGroup === 'CHE/BOT') {
                    $displayCategory = 'CUMULATIVE (CHE/BOT) MARKS';
                } else {
                    $displayCategory = $baseCategory . ' (' . $subjectGroup . ') MARKS';
                }
            }

            $report->push([
                'category'   => $displayCategory,
                'type'       => $type,
                'rows'       => $data,
                'max_marks'  => $categoryMaxMarks,
                'total_max'  => $totalMax,
                'averages'   => $averages,
                'average_180' => $average180
            ]);
        }

        return $report->values();
    }

    private function buildMergedReport($rows, $groupField = null, $includeOverallTop = false, $section = null, $isWeekend = false)
    {
        $groups = $groupField
            ? $rows->groupBy($groupField)
            : $rows->map(fn($r) => collect([$r]));

        $result = collect();
        $i = 0;

        foreach ($groups as $groupKey => $group) {
            $i++;

            $dates = $group->pluck('parsed_date')->filter()->sort();
            $date = $dates->first();

            $subjects = $this->allSubjectTotals($group);

            foreach ($group as $examRow) {
                if (($examRow->_is_absent_exam ?? false) !== true) {
                    continue;
                }

                $examSubject = $examRow->subject ?? null;

                if (!$examSubject) {
                    continue;
                }

                $examRecords = DB::table('examsubjectreport')
                    ->where('subject', $examSubject)
                    ->where('sec', $section)
                    ->get();

                $subjectMap = [
                    'phy' => 'PHYSICS',
                    'che' => 'CHEMISTRY',
                    'bot' => 'BOTANY',
                    'zoo' => 'ZOOLOGY',
                    'bio' => 'BIOLOGY',
                ];

                foreach ($subjectMap as $key => $label) {
                    $conducted = $examRecords->contains(function ($record) use ($key) {
                        return ((int) ($record->{$key . '_r'} ?? 0)) > 0
                            || ((int) ($record->{$key . '_w'} ?? 0)) > 0
                            || ((int) ($record->{$key . '_l'} ?? 0)) > 0
                            || ((int) ($record->{$key . '_tot'} ?? 0)) > 0;
                    });

                    if ($conducted) {
                        $subjects[$label] = 'AB';
                    }
                }
            }

            $allSubjectsAbsent = collect($subjects)->filter(fn($value) => $value === 'AB')->isNotEmpty();
            $hasActualMark = collect($subjects)->contains(fn($value) => is_numeric($value));

            $firstRow = $group->first();
            $examNumber = $firstRow->_exam_number ?? null;

            if ($isWeekend && $examNumber !== null) {
                $displayExamName = 'Week - ' . $examNumber;
                $weekDates = $group->pluck('parsed_date')->filter()->sort();
                $weekStart = $weekDates->first();
                $weekEnd = $weekDates->last();

                if ($weekStart && $weekEnd) {
                    if ($weekStart->format('d-m-Y') === $weekEnd->format('d-m-Y')) {
                        $displayDate = $weekStart->format('d-m-Y');
                    } else {
                        $displayDate = $weekStart->format('d-m-Y') . ' To ' . $weekEnd->format('d-m-Y');
                    }
                } else {
                    $displayDate = '';
                }
            } else {
                $categorySubject = strtoupper(trim($firstRow->_category_subject ?? ''));

                if (str_contains(strtoupper($firstRow->_base_category ?? ''), 'CUMULATIVE') && $categorySubject !== '') {
                    if ($categorySubject === 'PHY/ZOO') {
                        $displayExamName = 'PHY/ZOO TEST';
                    } elseif ($categorySubject === 'CHE/BOT') {
                        $displayExamName = 'CHE/BOT TEST';
                    } else {
                        $displayExamName = $firstRow->_exam_name ?? $groupKey;
                    }

                    $displayDate = $date ? $date->format('d-m-Y') : ($firstRow->exdate ?? '');
                } else {
                    if ($examNumber !== null) {
                        $displayExamName = $firstRow->_base_category . ' - ' . $examNumber;
                    } else {
                        $displayExamName = $firstRow->_exam_name ?? $groupKey;
                    }

                    $displayDate = $date ? $date->format('d-m-Y') : ($firstRow->exdate ?? '');
                }
            }

            if ($hasActualMark) {
                $displayTotal = $this->sumOrNull($subjects);
            } elseif ($allSubjectsAbsent) {
                $displayTotal = 'AB';
            } else {
                $displayTotal = $this->sumOrNull($subjects);
            }

            $row = [
                'sno'      => $i,
                'exam'     => $displayExamName,
                'date'     => $displayDate,
                'subjects' => $subjects,
                'total'    => $displayTotal,
            ];

            if ($includeOverallTop) {
                $overallTop = null;
                $testName = trim($firstRow->subject ?? '');

                if ($testName !== '') {
                    $overallTop = DB::table('examsubjectreport')
                        ->where('subject', 'LIKE', '%' . $testName . '%')
                        ->whereNotNull('nettot')
                        ->orderBy('nettot', 'DESC')
                        ->value('nettot');
                }

                if ($overallTop === null) {
                    $examCategory = trim($firstRow->category ?? '');
                    $examDate = trim($firstRow->exdate ?? '');

                    if ($examCategory !== '' && $examDate !== '') {
                        $overallTop = DB::table('examsubjectreport')
                            ->where('category', $examCategory)
                            ->where('exdate', $examDate)
                            ->whereNotNull('nettot')
                            ->orderBy('nettot', 'DESC')
                            ->value('nettot');
                    }
                }
                $row['overall_top'] = $overallTop;
            }
            $result->push($row);
        }
        return $result->values();
    }

    private function allSubjectTotals($group)
    {
        $first = $group->first();

        if (!$first) {
            return [];
        }

        $subjectKeys = $this->detectSubjectKeys($first);
        $subjects = [];

        foreach ($subjectKeys as $key => $label) {
            $actualMark = null;
            $examExists = false;

            foreach ($group as $row) {
                if (($row->_is_absent_exam ?? false) === false) {
                    $r = (int) ($row->{$key . '_r'} ?? 0);
                    $w = (int) ($row->{$key . '_w'} ?? 0);
                    $l = (int) ($row->{$key . '_l'} ?? 0);

                    if ($r > 0 || $w > 0 || $l > 0) {
                        $examExists = true;

                        if (is_numeric($row->{$key . '_tot'} ?? null)) {
                            $actualMark = (int) ($row->{$key . '_tot'});
                        }
                    }

                    if (property_exists($row, $key . '_tot') && $row->{$key . '_tot'} !== null && ($r > 0 || $w > 0 || $l > 0)) {
                        $examExists = true;
                    }
                } else {
                    $baseCategory = strtoupper(trim($row->_base_category ?? ''));
                    if (str_contains($baseCategory, 'GRAND')) {
                        if ($label === 'PHYSICS' || $label === 'CHEMISTRY' || $label === 'BOTANY') {
                            $examExists = true;
                        }
                        continue;
                    }
                    $examSubject = strtoupper(trim($row->_category_subject ?? ''));
                    if ($examSubject === $label) {
                        $examExists = true;
                    }
                    if ($examSubject !== '') {
                        $parts = preg_split('/\s*\/\s*/', $examSubject);
                        foreach ($parts as $part) {
                            $part = strtoupper(trim($part));
                            $matches = (($part === 'PHY' || $part === 'PHYSICS') && $label === 'PHYSICS')
                                || (($part === 'CHE' || $part === 'CHEMISTRY') && $label === 'CHEMISTRY')
                                || (($part === 'BOT' || $part === 'BOTANY') && $label === 'BOTANY')
                                || (($part === 'ZOO' || $part === 'ZOOLOGY') && $label === 'ZOOLOGY');

                            if ($matches) {
                                $examExists = true;
                                break;
                            }
                        }
                    }
                }
            }

            if ($actualMark !== null) {
                $subjects[$label] = $actualMark;
            } elseif ($examExists) {
                $subjects[$label] = 'AB';
            } else {
                $subjects[$label] = null;
            }
        }
        return $subjects;
    }
    private function detectSubjectKeys($row)
    {
        $labels = [
            'phy' => 'PHYSICS',
            'che' => 'CHEMISTRY',
            'bot' => 'BOTANY',
            'zoo' => 'ZOOLOGY',
            'bio' => 'BIOLOGY',
        ];

        $keys = [];

        foreach ($labels as $key => $label) {
            if (property_exists($row, $key . '_tot')) {
                $keys[$key] = $label;
            }
        }
        return $keys;
    }

    private function sumOrNull(array $subjects)
    {
        $values = [];

        foreach ($subjects as $value) {
            if ($value !== null && is_numeric($value)) {
                $values[] = $value;
            }
        }

        return empty($values) ? null : array_sum($values);
    }

    private function parseDate($exdate)
    {
        $exdate = trim((string) $exdate);

        if ($exdate === '' || strtoupper($exdate) === 'NULL') {
            return null;
        }

        foreach (['d-m-Y', 'd.m.Y', 'd/m/Y', 'Y-m-d'] as $format) {
            try {
                return Carbon::createFromFormat($format, $exdate)->startOfDay();
            } catch (\Exception $e) {
            }
        }

        try {
            return Carbon::parse($exdate)->startOfDay();
        } catch (\Exception $e) {
            return null;
        }
    }
    public function allotment(Request $request)
    {
        $user = auth()->user();
        $query = Student::with(['branch', 'hostel'])
            ->leftJoin('hostel_rooms', function ($join) {
                $join->on('hostel_rooms.hostel_id', '=', 'student.hostel_id')
                    ->on('hostel_rooms.room_no', '=', 'student.room_no')
                    ->on('hostel_rooms.cart_no', '=', 'student.cots_no');
            })
            ->select(
                'student.*',
                'hostel_rooms.floor as hostel_floor'
            )
            ->when($this->academic_year, fn($q) => $q->where('academic_year', $this->academic_year))
            ->when($user && strtolower(trim($user->type ?? '')) !== 'admin', function ($q) use ($user) {
                $branchIds = array_filter(
                    explode(',', $user->branch_ids ?? '')
                );
                if (empty($branchIds) && $user->branch) {
                    $branchIds = [$user->branch];
                }
                $q->whereIn('campus', $branchIds);
            })
            ->when($request->filled('branch_id') || $request->filled('campus'), function ($q) use ($request) {
                $branch = $request->branch_id ?? $request->campus;
                $q->where('campus', $branch);
            })
            ->when($request->filled('course'), function ($q) use ($request) {
                $q->where('course', $request->course);
            })
            ->when($request->filled('coaching_type'), function ($q) use ($request) {
                $q->where('coaching_type', $request->coaching_type);
            })
            ->when($request->filled('batch'), function ($q) use ($request) {
                $q->where('batch', $request->batch);
            })
            ->when($request->filled('section'), function ($q) use ($request) {
                $q->where('section', $request->section);
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $search = $request->search;
                $q->where(function ($query) use ($search) {
                    $query->where('student_id', 'like', "%{$search}%")
                        ->orWhere('student_name', 'like', "%{$search}%")
                        ->orWhere('user_name', 'like', "%{$search}%")
                        ->orWhere('father_ph_no', 'like', "%{$search}%")
                        ->orWhere('mother_ph_no', 'like', "%{$search}%")
                        ->orWhere('batch', 'like', "%{$search}%")
                        ->orWhere('section', 'like', "%{$search}%");
                });
            });

        if ($request->view == 'website_login' && $request->filled('student_id')) {
            $student = $query->where('student.id', $request->student_id)->firstOrFail();
            $students = collect([$student]);
            $branchname = $student->branch->name ?? '';
            $pdf = Pdf::loadView('pdf.websitelogin', compact('students', 'branchname'));
            return $pdf->download('Website_Login_Details_' . $student->student_id . '.pdf');
        }
        if ($request->view == 'hostel_verification' && $request->filled('student_id')) {
            $student = $query->where('student.id', $request->student_id)->firstOrFail();
            $students = collect([$student]);
            $pdf = Pdf::loadView('pdf.hostelverification', compact('students'));
            return $pdf->download('Hostel_Verification' . $student->student_id . '.pdf');
        }
        if ($request->view == 'hostel_allotment' && $request->filled('student_id')) {
            $student = $query->where('student.id', $request->student_id)->firstOrFail();
            $students = collect([$student]);
            $pdf = Pdf::loadView('pdf.hostelallotment', compact('students'));
            return $pdf->download('hostel_allotment' . $student->student_id . '.pdf');
        }

        $students = [];
        if ($request->filled('course') || $request->filled('search')) {
            $students = $query->get();
        }

        return view('report.allotment', compact('students'));
    }
    public function visitorVerification(Request $request)
    {
        $students = collect();
        $selectedStudent = null;
        $visitors = collect();

        if ($request->filled('search')) {
            $search = $request->search;
            $students = Student::where(function ($q) use ($search) {
                $q->where('student_id', 'like', "%{$search}%")
                    ->orWhere('student_name', 'like', "%{$search}%");
            })->where('academic_year', $this->academic_year)->where('coaching_type', 'OFFLINE')->get();
        }
        if ($request->filled('student_id')) {
            $selectedStudent = Student::where('student_id', $request->student_id)->where('academic_year', $this->academic_year)->first();
            if ($selectedStudent) {
                $visitors = collect([$selectedStudent]);
            }
        }

        return view('report.verification', compact('students', 'selectedStudent', 'visitors'));
    }
}
