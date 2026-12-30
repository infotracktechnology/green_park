<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Student;
use Illuminate\Http\Request;
use App\Models\Chairmanvideo;
use App\Providers\FcmServiceProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\StudentLog;

class ChairmanVideoController extends Controller
{
    public function index(Request $request)
    {
        $chairmanvideos = Chairmanvideo::where('academic_year', $this->academic_year)
            ->when(auth()->user()->branch, fn($q) => $q->where('branch', 'like', '%' . auth()->user()->branch . '%'))
            ->when($request->coaching_type, fn($q) => $q->where('coaching_type', 'like', '%' . $request->coaching_type . '%'))
            ->latest()->get();

        if ($request->wantsJson()) {
            $ids = $chairmanvideos->pluck('id');
            $seenByVideo = [];

            if ($ids->isNotEmpty()) {
                $actions = [];
                foreach ($ids as $id) {
                    $actions[] = 'Seen Chairman Video - ' . $id;
                    $actions[] = 'Seen Chairman Video -' . $id;
                }

                $logs = StudentLog::where('student_log.module', 'Chairman Video')
                    ->whereIn('student_log.action', $actions)
                    ->join('student', 'student.student_id', '=', 'student_log.student_id')
                    ->select('student_log.action', 'student_log.student_id')
                    ->get();

                foreach ($logs as $log) {
                    if (preg_match('/(\d+)$/', trim($log->action), $matches)) {
                        $vid = (int) $matches[1];
                        $seenByVideo[$vid][$log->student_id] = true;
                    }
                }
            }

            $chairmanvideos->transform(function ($video) use ($seenByVideo) {
                $video->seen_count = count($seenByVideo[$video->id] ?? []);
                return $video;
            });

            return response()->json(['status' => true, 'chairmanvideos' => $chairmanvideos], 200);
        }

        return view('chairmanvideo.index', compact('chairmanvideos'));
    }

    public function show(Request $request, Chairmanvideo $chairmanvideo)
    {
        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'chairmanvideo' => $chairmanvideo]);
        }

        return redirect()->route('chairmanvideo.index');
    }

    public function create()
    {

        return view('chairmanvideo.create');
    }
    public function store(Request $request, FcmServiceProvider $fcm)
    {
        $data = $request->all();

        foreach (['coaching_type', 'branch', 'category', 'batch', 'section'] as $field) {
            $data[$field] = isset($data[$field]) ? implode(',', $data[$field]) : null;
        }

        if (isset($data['usertype']) && $data['usertype'] === 'INDIVIDUAL') {
            $data['gender'] = null;
            $data['section'] = null;
        } elseif (isset($data['usertype']) && $data['usertype'] === 'GROUP') {
            $data['students'] = null;
            if (empty($data['gender'])) {
                $data['gender'] = 'All';
            }
        }

        $data['start_at'] = $request->filled('start_at') ? $request->start_at : null;
        $data['end_at'] = $request->filled('end_at') ? $request->end_at : null;

        if ($request->hasFile('attachment')) {
            $fileName = time() . '.' . $request->attachment->extension();
            $request->attachment->move(public_path('chairman/video'), $fileName);
            $data['attachment'] = 'chairman/video/' . $fileName;
        }

        $chairmanvideo = Chairmanvideo::create($data);

        try {
            $tokens = $chairmanvideo->StudentList()->map(fn($student) => $student->device_token)->filter()->unique()->values()->toArray();

            if (!empty($tokens)) {
                foreach (array_chunk($tokens, 500) as $chunk) {
                    $fcm->sendMulticast($chunk, "There is an Chairman video from GPCC", $chairmanvideo->title, env('APP_LOGO'), [], "Chairman Video");
                }
            }
        } catch (\Throwable $e) {
            Log::error('FCM Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => 'Chairman video created successfully.', 'data' => $chairmanvideo], 200);
        }

        return redirect()->route('chairmanvideo.index')->with('success', 'Chairman video created successfully.');
    }

    public function edit(Request $request, Chairmanvideo $chairmanvideo)
    {
        $type = Student::StudentFilterQuery($chairmanvideo->branch, $chairmanvideo->course, null, null, null)->select('coaching_type')->distinct()->get()->pluck('coaching_type')->toArray();

        $section = Student::StudentFilterQuery($chairmanvideo->branch, $chairmanvideo->course, $chairmanvideo->type, $chairmanvideo->category, $chairmanvideo->batch, $chairmanvideo->gender)->select('section')->distinct()->orderBy('section')->get()->pluck('section')->toArray();

        $students = Student::StudentFilterQuery($chairmanvideo->branch, $chairmanvideo->course, $chairmanvideo->type, null, null)->get()->pluck('student_name', 'student_id')->toArray();

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'chairmanvideo' => $chairmanvideo, 'type' => $type, 'section' => $section, 'students' => $students]);
        }

        return view('chairmanvideo.edit', compact('chairmanvideo', 'type', 'section', 'students'));
    }
    public function update(Request $request, Chairmanvideo $chairmanvideo)
    {
        $data = $request->all();

        foreach (['coaching_type', 'branch', 'category', 'batch', 'section'] as $field) {
            $data[$field] = isset($data[$field]) ? implode(',', $data[$field]) : null;
        }

        if (isset($data['usertype']) && $data['usertype'] === 'INDIVIDUAL') {
            $data['gender'] = null;
            $data['section'] = null;
        } elseif (isset($data['usertype']) && $data['usertype'] === 'GROUP') {
            $data['students'] = null;
            if (empty($data['gender'])) {
                $data['gender'] = 'All';
            }
        }

        $data['start_at'] = $request->filled('start_at') ? $request->start_at : null;
        $data['end_at'] = $request->filled('end_at') ? $request->end_at : null;

        if ($request->hasFile('attachment')) {
            if ($chairmanvideo->attachment && file_exists(public_path($chairmanvideo->attachment))) {
                unlink(public_path($chairmanvideo->attachment));
            }
            $fileName = time() . '.' . $request->attachment->extension();
            $request->attachment->move(public_path('chairman/video'), $fileName);
            $chairmanvideo->attachment = 'chairman/video/' . $fileName;
        }

        $chairmanvideo->update($data);

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => 'Video updated successfully!', 'data' => $chairmanvideo], 200);
        }

        return redirect()->route('chairmanvideo.index')->with('success', 'Video updated successfully!');
    }
    public function destroy(Request $request, $id = null)
    {
        if ($request->has('ids')) {
            $ids = $request->ids;
            foreach ($ids as $chairmanvideoId) {
                StudentLog::where('module', 'Chairman Video')->where(function ($query) use ($chairmanvideoId) {
                    $query->where('action', 'seen Chairman Video - ' . $chairmanvideoId);
                })
                    ->delete();
            }
            Chairmanvideo::whereIn('id', $request->ids)->delete();
        }
        return redirect()->back()->with('success', 'Chairman video deleted successfully.');
    }
    public function chairmanvideo(Request $request)
    {
        $student = Student::where('student_id', auth()->user()->student_id)->first();
        $chairmanvideos = Chairmanvideo::ForStudent($student)->latest()->get();
        $chairmanvideos = $chairmanvideos->groupBy(function ($video) {
            return $video->created_at ? $video->created_at->format('d-m-Y') : 'N/A';
        });
        return view('student.chairmanvideo', compact('chairmanvideos'));
    }

    public function video(Request $request, $id)
    {
        $id = base64_decode($id);
        return view('layouts.video', compact('id'));
    }
}
