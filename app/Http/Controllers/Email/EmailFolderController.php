<?php

namespace App\Http\Controllers\Email;

use App\Http\Controllers\Concerns\EmailApiResponses;
use App\Http\Controllers\Controller;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignFolder;
use App\Services\Email\EmailFolderService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmailFolderController extends Controller
{
    use EmailApiResponses;

    public function __construct(private EmailFolderService $folders) {}

    public function index()
    {
        return response()->json([
            'data' => $this->folders->serializeAll(),
            // Counters for the "All campaigns" and "No folder" entries of the folder tree.
            'meta' => [
                'total_campaigns' => EmailCampaign::count(),
                'unfiled_campaigns' => EmailCampaign::whereNull('folder_id')->count(),
            ],
            'status_code' => 200,
            'message' => 'Email folders retrieved successfully.',
            'status' => true,
        ]);
    }

    public function store(Request $request)
    {
        $input = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'parent_id' => ['nullable', 'integer', Rule::exists('email_campaign_folders', 'id')],
        ]);
        $folder = $this->folders->create($input['name'], $input['parent_id'] ?? null, $request->user()->id);

        return $this->ok($this->one($folder->id), 'Folder created successfully.', 201);
    }

    /** Rename and/or move a folder (parent_id null = top level). */
    public function update(Request $request, EmailCampaignFolder $folder)
    {
        $input = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('email_campaign_folders', 'id')],
        ]);
        $this->folders->update($folder, $input);

        return $this->ok($this->one($folder->id), 'Folder updated successfully.');
    }

    /** Only the folder is removed: its campaigns and sub-folders move up one level. */
    public function destroy(EmailCampaignFolder $folder)
    {
        $moved = $this->folders->delete($folder);

        return $this->ok($moved, 'Folder deleted. Its campaigns and sub-folders were moved up one level.');
    }

    /** Move any campaigns (whatever their status) into a folder, or out of folders with folder_id null. */
    public function moveCampaigns(Request $request)
    {
        $input = $request->validate([
            'campaign_ids' => ['required', 'array', 'min:1', 'max:200'],
            'campaign_ids.*' => ['integer', Rule::exists('email_campaigns', 'id')],
            'folder_id' => ['present', 'nullable', 'integer', Rule::exists('email_campaign_folders', 'id')],
        ]);
        $count = $this->folders->moveCampaigns($input['campaign_ids'], $input['folder_id']);

        return $this->ok(['moved' => $count], $count.' campaign(s) moved.');
    }

    private function one(int $id): array
    {
        return collect($this->folders->serializeAll())->firstWhere('id', $id);
    }
}
