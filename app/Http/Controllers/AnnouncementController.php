<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use Illuminate\Http\Request;
use App\Models\Announcement;
use Illuminate\Support\Facades\DB;
use App\Models\Branch;
use App\Models\Student;
use App\Providers\FcmServiceProvider;
use App\Http\Controllers\HomeController;
use App\Jobs\SendAnnouncementNotification;
use Illuminate\Support\Facades\Log;
use App\Models\StudentLog;
use Illuminate\Support\Facades\Storage;

class AnnouncementController extends Controller
{

    public function index(Request $request)
    {
        $announcements = Announcement::where('academic_year', $this->academic_year)
            ->when(auth()->user()->branch, fn($q) => $q->where('branch', 'like', '%' . auth()->user()->branch . '%'))->when($request->coaching_type, fn($q) => $q->where('coaching_type', 'like', '%' . $request->coaching_type . '%'))->latest()->get();

        if ($request->wantsJson()) {
            $ids = $announcements->pluck('id');
            $seenByAnnouncement = [];

            if ($ids->isNotEmpty()) {
                $actions = [];
                foreach ($ids as $id) {
                    $actions[] = 'Seen Announcements - ' . $id;
                    $actions[] = 'Seen Announcements -' . $id;
                }

                $logs = StudentLog::where('student_log.module', 'Announcements')
                    ->whereIn('student_log.action', $actions)
                    ->join('student', 'student.student_id', '=', 'student_log.student_id')
                    ->select('student_log.action', 'student_log.student_id')
                    ->get();

                foreach ($logs as $log) {
                    if (preg_match('/(\d+)$/', trim($log->action), $matches)) {
                        $aid = (int) $matches[1];
                        $seenByAnnouncement[$aid][$log->student_id] = true; // unique students
                    }
                }
            }

            $announcements->transform(function ($announcement) use ($seenByAnnouncement) {
                $announcement->seen_count = count($seenByAnnouncement[$announcement->id] ?? []);
                return $announcement;
            });

            return response()->json(['status' => true, 'announcements' => $announcements], 200);
        }

        return view('announcement.index', compact('announcements'));
    }

    public function create()
    {

        return view('announcement.create');
    }

    public function show(Request $request, Announcement $announcement)
    {
        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'announcement' => $announcement]);
        }

        return redirect()->route('announcement.index');
    }


    public function store(Request $request, FcmServiceProvider $fcm)
    {
        $data = $request->except(['_token', '_method', 'existing_attachment']);

        foreach (['coaching_type', 'branch', 'batch', 'category', 'section'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = is_array($data[$field]) ? implode(',', $data[$field]) : $data[$field];
            } else {
                $data[$field] = null;
            }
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

        $data['is_schedule'] = $request->has('is_schedule') ? 1 : 0;
        if ($data['is_schedule'] == 0) {
            $data['start_at'] = null;
        }

        $data['student_ids'] = [];
        $attachments = [];

        if ($request->hasFile('attachment')) {
            $destinationPath = 'assets/attachments';
            if (!file_exists($destinationPath)) {
                mkdir($destinationPath, 0777, true);
            }
            foreach ($request->file('attachment') as $file) {
                if ($file && $file->isValid()) {
                    $originalName = $file->getClientOriginalName();
                    $fileName = time() . '-' . uniqid() . '-' . $originalName;
                    $path = $file->storeAs('announcement', $fileName, 's3_commucication');
                    $attachments[] = Storage::disk('s3_commucication')->url($path);
                }
            }
        }

        $data['attachment'] = !empty($attachments) ? array_values($attachments) : null;
        $announcement = Announcement::create($data);

        try {
            $tokens = $announcement->StudentList()->map(fn($student) => $student->device_token)->filter()->unique()->values()->toArray();

            if (!empty($tokens)) {
                foreach (array_chunk($tokens, 500) as $chunk) {
                    $fcm->sendMulticast($chunk, "There is an announcement from GPCC", $announcement->title, env('APP_LOGO'), [], "Announcements");
                }
            }
        } catch (\Throwable $e) {
            Log::error('FCM Error: ' . $e->getMessage(), ['trace' => $e->getTraceAsString()]);
        }

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => 'Announcement created successfully.', 'data' => $announcement], 200);
        }

        return to_route('announcement.index')->with('success', 'Announcement created successfully.');
    }

    public function edit(Request $request, Announcement $announcement)
    {
        $type = Student::StudentFilterQuery($announcement->branch, $announcement->course, null, null, null)->select('coaching_type')->distinct()->get()->pluck('coaching_type')->toArray();

        $coachingType = $announcement->coaching_type ?? $announcement->type;
        $section = Student::StudentFilterQuery($announcement->branch, $announcement->course, $coachingType, $announcement->category, $announcement->batch, $announcement->gender)->select('section')->distinct()->orderBy('section')->get()->pluck('section')->toArray();

        $students = Student::StudentFilterQuery($announcement->branch, $announcement->course, $coachingType, null, null)->get()->pluck('student_name', 'student_id')->toArray();

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'announcement' => $announcement, 'type' => $type, 'section' => $section, 'students' => $students]);
        }

        return view('announcement.edit', compact('announcement', 'type', 'section', 'students'));
    }


    public function update(Request $request, Announcement $announcement)
    {
        $data = $request->except(['_token', '_method', 'existing_attachment']);

        foreach (['coaching_type', 'branch', 'batch', 'category', 'section'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = is_array($data[$field]) ? implode(',', $data[$field]) : $data[$field];
            } else {
                $data[$field] = null;
            }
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

        $data['is_schedule'] = $request->has('is_schedule') ? 1 : 0;
        if ($data['is_schedule'] == 0) {
            $data['start_at'] = null;
        }

        $data['student_ids'] = $announcement->student_ids ?? [];

        // Retain remaining existing attachments
        $attachments = [];
        if ($request->has('existing_attachment')) {
            $existing = $request->input('existing_attachment');
            if (is_array($existing)) {
                $attachments = array_values(array_filter($existing));
            } elseif (is_string($existing) && !empty($existing)) {
                $attachments = [$existing];
            }
        }

        // Upload and append new files
        if ($request->hasFile('attachment')) {
            $destinationPath = 'assets/attachments';
            if (!file_exists($destinationPath)) {
                mkdir($destinationPath, 0777, true);
            }
            foreach ($request->file('attachment') as $file) {
                if ($file && $file->isValid()) {
                    $originalName = $file->getClientOriginalName();
                    $fileName = time() . '-' . uniqid() . '-' . $originalName;
                    $path = $file->storeAs('announcement', $fileName, 's3_commucication');
                    $attachments[] = Storage::disk('s3_commucication')->url($path);
                }
            }
        }

        $data['attachment'] = !empty($attachments) ? array_values($attachments) : null;
        $announcement->update($data);

        if ($request->wantsJson()) {
            return response()->json(['status' => true, 'message' => 'Announcement details updated successfully.', 'data' => $announcement], 200);
        }

        return redirect()->route('announcement.index')->with('success', 'Announcement details successfully updated.');
    }


    // public function destroy(Request $request, $id = null)
    // {
    //     if ($request->has('ids')) {
    //         Announcement::whereIn('id', $request->ids)->delete();
    //     }
    //     return redirect()->back()->with('success', 'Announcement deleted successfully.');
    // }

    public function destroy(Request $request, $id = null)
    {
        if ($request->has('ids')) {
            $ids = $request->ids;
            foreach ($ids as $announcementId) {
                $announcement = Announcement::find($announcementId);
                if ($announcement) {
                    if (!empty($announcement->attachment)) {
                        $attachments = is_array($announcement->attachment) ? $announcement->attachment : json_decode($announcement->attachment, true);
                        if (is_array($attachments)) {
                            foreach ($attachments as $attachment) {
                                if (str_contains($attachment, 'amazonaws.com')) {
                                    $path = parse_url($attachment, PHP_URL_PATH);
                                    $s3Path = ltrim($path, '/');
                                    Storage::disk('s3_commucication')->delete($s3Path);
                                } else {
                                    $filePath = public_path($attachment);
                                    if (file_exists($filePath)) {
                                        unlink($filePath);
                                    }
                                }
                            }
                        }
                    }

                    StudentLog::where('module', 'Announcements')->where(function ($query) use ($announcementId) {
                        $query->where('action', 'Seen Announcements - ' . $announcementId)
                            ->orWhere('action', 'Seen Announcements -' . $announcementId)
                            ->orWhere('action', 'Downloaded Announcements - ' . $announcementId);
                    })
                        ->delete();

                    $announcement->delete();
                }
            }
        }

        return redirect()->back()->with('success', 'Announcement deleted successfully.');
    }


    public function notification(Request $request)
    {
        $student = Student::where('student_id', auth()->user()->student_id)->first();
        $announcements = Announcement::ForStudent($student)->latest()->get();
        return view('student.notification', compact('announcements'));
    }
}
