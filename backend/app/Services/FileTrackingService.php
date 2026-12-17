<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\Department;
use App\Models\FileMovement;
use App\Models\Member;
use App\Models\MemberFile;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Module 21: physical member file tracking (dispatch, receive, recall, movement history). */
class FileTrackingService
{
    public function registry(): Department
    {
        return Department::where('is_registry', true)->where('is_active', true)->first()
            ?? throw new BusinessException('No registry department is set up (HR Setup > Departments, tick "Registry department").');
    }

    /** The member's file, opened in the registry the first time it is needed. */
    public function fileFor(Member $m): MemberFile
    {
        return MemberFile::firstOrCreate(['member_id' => $m->id], ['file_no' => $m->member_no ?? 'APP'.$m->id, 'department_id' => $this->registry()->id, 'status' => 'in_registry']);
    }

    /** @param array $items [{member_id, to_department_id, carrier, remarks}] */
    public function dispatch(array $items, User $u): int
    {
        return DB::transaction(function () use ($items, $u) {
            $n = 0;
            foreach ($items as $i) {
                $file = $this->fileFor(Member::findOrFail($i['member_id']));
                if ($file->status === 'in_transit') {
                    throw new BusinessException("File {$file->file_no} is already in transit. It must be received before it moves again.");
                }
                if ((int) $file->department_id === (int) $i['to_department_id']) {
                    throw new BusinessException("File {$file->file_no} is already in that department.");
                }
                if (! $u->is_system_admin && $u->department_id && (int) $file->department_id !== (int) $u->department_id) {
                    throw new BusinessException("File {$file->file_no} is not in your department, so you cannot dispatch it.");
                }
                FileMovement::create(['member_file_id' => $file->id, 'from_department_id' => $file->department_id, 'to_department_id' => $i['to_department_id'],
                    'carrier' => $i['carrier'] ?? null, 'remarks' => $i['remarks'] ?? null, 'type' => 'dispatch', 'dispatched_by' => $u->id, 'dispatched_at' => now()]);
                $file->update(['status' => 'in_transit']);
                $n++;
            }

            return $n;
        });
    }

    /** Only users in the destination department (or the System Administrator) can receive a file. */
    public function receive(array $movementIds, User $u): int
    {
        return DB::transaction(function () use ($movementIds, $u) {
            $n = 0;
            foreach (FileMovement::with('file')->whereIn('id', $movementIds)->where('status', 'in_transit')->get() as $mv) {
                if (! $u->is_system_admin && (int) $u->department_id !== (int) $mv->to_department_id) {
                    throw new BusinessException("File {$mv->file->file_no} was sent to another department; only that department can receive it.");
                }
                $mv->update(['status' => 'received', 'received_by' => $u->id, 'received_at' => now()]);
                $dept = Department::find($mv->to_department_id);
                $mv->file->update(['department_id' => $mv->to_department_id, 'status' => $dept?->is_registry ? 'in_registry' : 'out']);
                $n++;
            }

            return $n;
        });
    }

    /** Registry calls files back. Creates an in-transit movement back to the registry. */
    public function recall(array $fileIds, User $u): int
    {
        $registry = $this->registry();
        if (! $u->is_system_admin && (int) $u->department_id !== $registry->id) {
            throw new BusinessException('Only registry staff can recall files.');
        }

        return DB::transaction(function () use ($fileIds, $u, $registry) {
            $n = 0;
            foreach (MemberFile::whereIn('id', $fileIds)->where('status', 'out')->get() as $file) {
                FileMovement::create(['member_file_id' => $file->id, 'from_department_id' => $file->department_id, 'to_department_id' => $registry->id,
                    'type' => 'recall', 'remarks' => 'Recalled by registry', 'dispatched_by' => $u->id, 'dispatched_at' => now()]);
                $file->update(['status' => 'in_transit']);
                $n++;
            }

            return $n;
        });
    }
}
