<?php

namespace App\Http\Controllers;

use App\Models\TaWork;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class TaWorkExcelController extends Controller
{
    /**
     * Display a listing of TA Job Excel uploads with role-based visibility.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $isAdmin = $user->hasRole('super-admin') || $user->hasRole('admin');
        $isLead = $user->hasRole('ta-team-lead') || $user->hasRole('manager') || $isAdmin;

        $query = TaWork::with(['uploadedBy.roles', 'uploadedBy.employee']);

        if ($isAdmin) {
            // Admin sees all TA Job Excel uploads
        } elseif ($isLead) {
            // Team Lead sees work uploaded by themselves + their team members / TA users
            $allowedUserIds = $this->getAllowedTeamUserIds($user);
            $query->whereIn('uploaded_by', $allowedUserIds);
        } else {
            // Standard TA sees ONLY their own uploaded work
            $query->where('uploaded_by', $user->id);
        }

        // 1. Text Search Filter (Title or Description)
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        // 2. Uploaded By Filter (For Lead & Admin)
        if ($request->filled('uploaded_by')) {
            $query->where('uploaded_by', $request->uploaded_by);
        }

        // 3. Date Filter
        if ($request->filled('date')) {
            $query->whereDate('created_at', $request->date);
        }

        $taWorks = $query->latest()->paginate(10)->withQueryString();

        // Get list of selectable users for filter dropdown
        $usersList = collect();
        if ($isAdmin) {
            $usersList = User::whereHas('roles', function ($rq) {
                $rq->whereIn('slug', ['talent-acquisition', 'ta-team-lead', 'super-admin', 'admin']);
            })->orWhere('department', 'Talent')->orWhere('department', 'TA')->get();
        } elseif ($isLead) {
            $allowedUserIds = $this->getAllowedTeamUserIds($user);
            $usersList = User::whereIn('id', $allowedUserIds)->get();
        }

        return view('ta.excel.index', compact('taWorks', 'usersList', 'isAdmin', 'isLead'));
    }

    /**
     * Show form for uploading a new TA Job Excel file.
     */
    public function create()
    {
        return view('ta.excel.create');
    }

    /**
     * Store newly uploaded TA Job Excel file or Google Sheet URL.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'file_url' => 'nullable|url|max:2000',
            'excel_file' => 'nullable|file|mimes:xlsx,xls,csv|max:10240',
        ], [
            'file_url.url' => 'Please enter a valid Google Sheets or external URL (e.g. https://docs.google.com/spreadsheets/d/...).',
            'excel_file.mimes' => 'Only Excel (.xlsx, .xls) and CSV (.csv) files are allowed.',
            'excel_file.max' => 'The uploaded file size must not exceed 10 MB.',
        ]);

        if (empty($request->file_url) && !$request->hasFile('excel_file')) {
            return back()->withInput()->withErrors(['excel_file' => 'Please either upload an Excel file or provide a Google Sheets URL (or both).']);
        }

        $filePath = null;
        $originalName = null;

        if ($request->hasFile('excel_file')) {
            $file = $request->file('excel_file');
            $originalName = $file->getClientOriginalName();
            $storedName = 'ta_work_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $filePath = $file->storeAs('ta_work_excels', $storedName, 'public');
        }

        $taWork = TaWork::create([
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'file_url' => isset($validated['file_url']) ? trim($validated['file_url']) : null,
            'file_path' => $filePath,
            'file_name' => $originalName,
            'uploaded_by' => auth()->id(),
        ]);

        ActivityLogger::log(
            'TA Job Excel Uploaded',
            "Uploaded TA job excel/link for title '{$taWork->title}'",
            TaWork::class,
            $taWork->id
        );

        return redirect()->route('ta.excel.index')
            ->with('success', "TA Job Excel '{$taWork->title}' saved successfully.");
    }

    /**
     * Display details of a specific TA Job Excel upload.
     */
    public function show(TaWork $taWork)
    {
        $this->authorizeAccess($taWork);
        $taWork->load(['uploadedBy.roles', 'uploadedBy.employee']);

        return view('ta.excel.show', compact('taWork'));
    }

    /**
     * Show form for editing an uploaded TA Job Excel record.
     */
    public function edit(TaWork $taWork)
    {
        $this->authorizeAccess($taWork);

        return view('ta.excel.edit', compact('taWork'));
    }

    /**
     * Update an uploaded TA Job Excel record.
     */
    public function update(Request $request, TaWork $taWork)
    {
        $this->authorizeAccess($taWork);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'file_url' => 'nullable|url|max:2000',
            'excel_file' => 'nullable|file|mimes:xlsx,xls,csv|max:10240',
        ], [
            'file_url.url' => 'Please enter a valid Google Sheets or external URL (e.g. https://docs.google.com/spreadsheets/d/...).',
            'excel_file.mimes' => 'Only Excel (.xlsx, .xls) and CSV (.csv) files are allowed.',
            'excel_file.max' => 'The uploaded file size must not exceed 10 MB.',
        ]);

        $updateData = [
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'file_url' => isset($validated['file_url']) ? trim($validated['file_url']) : null,
        ];

        if ($request->hasFile('excel_file')) {
            if ($taWork->file_path && Storage::disk('public')->exists($taWork->file_path)) {
                Storage::disk('public')->delete($taWork->file_path);
            }

            $file = $request->file('excel_file');
            $originalName = $file->getClientOriginalName();
            $storedName = 'ta_work_' . time() . '_' . uniqid() . '.' . $file->getClientOriginalExtension();
            $filePath = $file->storeAs('ta_work_excels', $storedName, 'public');

            $updateData['file_path'] = $filePath;
            $updateData['file_name'] = $originalName;
        }

        $taWork->update($updateData);

        ActivityLogger::log(
            'TA Job Excel Updated',
            "Updated TA job excel record #{$taWork->id} title to '{$taWork->title}'",
            TaWork::class,
            $taWork->id
        );

        return redirect()->route('ta.excel.index')
            ->with('success', "TA Job Excel record '{$taWork->title}' updated successfully.");
    }

    /**
     * Securely download the uploaded Excel file.
     */
    public function download(TaWork $taWork)
    {
        $this->authorizeAccess($taWork);

        if (!$taWork->file_path || !Storage::disk('public')->exists($taWork->file_path)) {
            return back()->with('error', "Requested Excel file '{$taWork->file_name}' was not found on the server.");
        }

        return Storage::disk('public')->download($taWork->file_path, $taWork->file_name);
    }

    /**
     * Stream Excel / CSV file binary content for in-browser viewer.
     */
    public function streamFile(TaWork $taWork)
    {
        $this->authorizeAccess($taWork);

        if (!$taWork->file_path || !Storage::disk('public')->exists($taWork->file_path)) {
            abort(404, 'Excel file not found on server.');
        }

        $filePath = Storage::disk('public')->path($taWork->file_path);
        $ext = $taWork->file_extension;
        $mimeType = match($ext) {
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'csv' => 'text/csv',
            default => 'application/octet-stream',
        };

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . $taWork->file_name . '"',
        ]);
    }

    /**
     * Delete an uploaded TA Job Excel record.
     */
    public function destroy(TaWork $taWork)
    {
        $this->authorizeAccess($taWork);

        $title = $taWork->title;

        if ($taWork->file_path && Storage::disk('public')->exists($taWork->file_path)) {
            Storage::disk('public')->delete($taWork->file_path);
        }

        $taWork->delete();

        ActivityLogger::log(
            'TA Job Excel Deleted',
            "Deleted TA job excel record '{$title}'",
            TaWork::class,
            0
        );

        return redirect()->route('ta.excel.index')
            ->with('success', "TA Job Excel record '{$title}' deleted successfully.");
    }

    /**
     * Helper: Check role-based authorization access for a TA Job Excel record.
     */
    private function authorizeAccess(TaWork $taWork)
    {
        $user = auth()->user();

        if ($user->hasRole('super-admin') || $user->hasRole('admin')) {
            return true;
        }

        if ($user->hasRole('ta-team-lead') || $user->hasRole('manager')) {
            $allowedUserIds = $this->getAllowedTeamUserIds($user);
            if (in_array($taWork->uploaded_by, $allowedUserIds)) {
                return true;
            }
        }

        if ($taWork->uploaded_by == $user->id) {
            return true;
        }

        abort(403, 'Unauthorized access to this TA Job Excel upload.');
    }

    /**
     * Helper: Get team member user IDs for a TA Team Lead.
     */
    private function getAllowedTeamUserIds($user)
    {
        $teamUserIds = User::whereHas('employee', function ($q) use ($user) {
            $q->where('reporting_manager_id', $user->employee->id ?? 0);
        })->pluck('id')->toArray();

        $taUserIds = User::whereHas('roles', function ($rq) {
            $rq->whereIn('slug', ['talent-acquisition', 'ta-team-lead']);
        })->orWhere('department', 'Talent')->orWhere('department', 'TA')->pluck('id')->toArray();

        return array_unique(array_merge([$user->id], $teamUserIds, $taUserIds));
    }
}
