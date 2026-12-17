<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\FileMovement;
use App\Models\Member;
use App\Models\MemberFile;
use App\Models\Station;
use App\Services\FileTrackingService;
use Illuminate\Http\Request;

/** Module 21 Operations: station linkage and member file tracking. */
class RegistryController extends Controller
{
    public function __construct(protected FileTrackingService $files) {}

    // ------------------------------------------------------------ Station linkage
    public function stationMembers(Request $r)
    {
        $r->validate(['station_id' => 'required|exists:stations,id']);
        $station = Station::with('zone')->findOrFail($r->query('station_id'));
        $q = Member::where('station_id', $station->id)->orderBy('member_no');
        $page = $this->paginate($q, $r, ['member_no', 'first_name', 'last_name', 'payroll_no'], 50);

        return response()->json(['station' => $station, 'employer' => $station->zone?->employer_id ? \App\Models\Employer::find($station->zone->employer_id, ['id', 'name']) : null] + $page->toArray());
    }

    public function link(Request $r)
    {
        $d = $r->validate(['member_id' => 'required|exists:members,id', 'station_id' => 'nullable|exists:stations,id']);
        $m = Member::findOrFail($d['member_id']);
        $m->update(['station_id' => $d['station_id'] ?? null]);

        return $this->ok($d['station_id'] ? "{$m->full_name} linked to the station" : "{$m->full_name} removed from the station");
    }

    // ------------------------------------------------------------ File tracking
    protected function describe(MemberFile $f): MemberFile
    {
        $mv = $f->movements->first();

        return $f->setAttribute('last_movement', $mv)->setAttribute('member_name', $f->member?->full_name)->setAttribute('member_no', $f->member?->member_no);
    }

    /** Catalogue: every member file and where it is now. */
    public function catalogue(Request $r)
    {
        $q = MemberFile::with('member:id,member_no,first_name,last_name,payroll_no', 'department:id,name', 'movements')->orderBy('file_no')
            ->when($r->query('status'), fn ($q, $v) => $q->where('status', $v))
            ->when($r->query('department_id'), fn ($q, $v) => $q->where('department_id', $v))
            ->when($s = trim((string) $r->query('search')), fn ($q) => $q->where(fn ($w) => $w->where('file_no', 'like', "%{$s}%")
                ->orWhereHas('member', fn ($m) => $m->where('member_no', 'like', "%{$s}%")->orWhere('payroll_no', 'like', "%{$s}%")->orWhereRaw("CONCAT(first_name,' ',last_name) like ?", ["%{$s}%"]))));
        $page = $q->paginate(min(200, (int) $r->query('per_page', 25)));
        $page->getCollection()->transform(fn ($f) => $this->describe($f)->unsetRelation('movements'));

        return $page;
    }

    public function history(MemberFile $file)
    {
        $depts = Department::pluck('name', 'id');
        $users = \App\Models\User::pluck('name', 'id');

        return response()->json(FileMovement::where('member_file_id', $file->id)->latest('id')->get()->map(fn ($m) => $m->toArray() + [
            'from' => $depts[$m->from_department_id] ?? '—', 'to' => $depts[$m->to_department_id] ?? '—',
            'dispatched_by_name' => $users[$m->dispatched_by] ?? null, 'received_by_name' => $users[$m->received_by] ?? null,
        ]));
    }

    /** Files coming to the user's department (system administrators see all in transit). */
    public function incoming(Request $r)
    {
        $u = $this->user();
        $depts = Department::pluck('name', 'id');
        $q = FileMovement::with('file.member:id,member_no,first_name,last_name')->where('status', 'in_transit')->latest('id')
            ->when(! $u->is_system_admin, fn ($q) => $q->where('to_department_id', $u->department_id ?? 0));

        return response()->json(['department' => $u->department_id ? $depts[$u->department_id] ?? null : null, 'data' => $q->limit(500)->get()->map(fn ($m) => $m->toArray() + [
            'from' => $depts[$m->from_department_id] ?? '—', 'to' => $depts[$m->to_department_id] ?? '—', 'file_no' => $m->file->file_no,
            'member_name' => $m->file->member?->full_name, 'member_no' => $m->file->member?->member_no,
        ])]);
    }

    public function dispatch(Request $r)
    {
        $d = $r->validate(['items' => 'required|array|min:1', 'items.*.member_id' => 'required|exists:members,id', 'items.*.to_department_id' => 'required|exists:departments,id',
            'items.*.carrier' => 'nullable|string|max:80', 'items.*.remarks' => 'nullable|string|max:255']);
        $n = $this->files->dispatch($d['items'], $this->user());

        return $this->ok("{$n} file(s) dispatched");
    }

    public function receive(Request $r)
    {
        $d = $r->validate(['movement_ids' => 'required|array|min:1', 'movement_ids.*' => 'integer']);
        $n = $this->files->receive($d['movement_ids'], $this->user());
        if (! $n) {
            throw new BusinessException('Nothing was received. The files may already have been received.');
        }

        return $this->ok("{$n} file(s) received");
    }

    public function recall(Request $r)
    {
        $d = $r->validate(['file_ids' => 'required|array|min:1', 'file_ids.*' => 'integer']);
        $n = $this->files->recall($d['file_ids'], $this->user());

        return $this->ok("{$n} file(s) recalled to the registry");
    }
}
