<?php

namespace App\Actions\Announcement;

use App\Models\Announcement;
use Illuminate\Support\Facades\DB;

class UpdateAnnouncement
{
    public function execute(Announcement $model, array $data): Announcement
    {
        return DB::transaction(function () use ($model, $data): Announcement {
            $model = Announcement::query()->lockForUpdate()->findOrFail($model->id);
            if (DB::table('announcement_deliveries')->where('announcement_id', $model->id)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['announcement' => ['اطلاعیه منتشرشده قابل بازنویسی نیست؛ اطلاعیه جدید ثبت کنید.']]);
            }
            unset($data['building_id'], $data['created_by']);
            $model->update($data);
            return $model->refresh();
        });
    }
}
