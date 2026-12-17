<?php

namespace App\Http\Controllers;

use App\Models\Deliverable;
use App\Models\Project;
use App\Models\User;
use App\Models\SubtaskType;
use App\Models\DeliverableReassignment;
use App\Notifications\DeliverableUpdated;
use App\Http\Requests\StoreDeliverableRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Arr;

class DeliverableController extends Controller
{
    public function show(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $deliverable->load([
            'project.brand', 'parent', 'writer', 'approver', 'brandManager', 
            'coordinator', 'designer', 'revisionsHistory.user', 'revisionsHistory.fixedByUser',
            'approvalsHistory.user', 'reassignments.fromUser', 
            'reassignments.toUser', 'reassignments.reassignedBy'
        ]);

        $userRole = str_replace(' ', '', strtolower(auth()->user()->role));
        $isAdmin = $userRole === 'admin';
        
        $brand = $deliverable->project->brand()->with('members')->first();
        $users = $brand ? $brand->members : collect();
        
        $writers = (auth()->user()->isAdmin() || $users->whereIn('role', ['Writer', 'Assignee'])->isEmpty())
            ? User::whereIn('role', ['Writer', 'Assignee'])->orderBy('name')->get()
            : $users->whereIn('role', ['Writer', 'Assignee'])->values();
        $approvers = $users->whereIn('role', ['Approver', 'Approver Coordinator']);
        $brandManagers = $users->where('role', 'Brand Manager');
        $coordinators = $users->whereIn('role', ['Coordinator', 'Approver Coordinator']);
        $designers = User::where('role', 'Designer')->orderBy('name')->get();
        
        $stages = $deliverable->getStages();

        // Get subtasks if it's a parent task
        if (!$deliverable->parent_deliverable_id) {
            $deliverable->load('subtasks');
        }

        $deliverable->append(['subtask_type', 'subtask_copy', 'subtask_type_colors', 'associates', 'revisions_history', 'approvals_history', 'reassignments_history', 'workflow_stages', 'is_other_deliverable', 'is_direct_design']);

        if (request()->wantsJson() || request()->ajax()) {
            $deliverable->load(['writer', 'designer', 'brandManager', 'approver', 'coordinator', 'furtherApprover', 'project.brand']);
            return response()->json($deliverable);
        }

        return view('deliverables.show', compact('deliverable', 'userRole', 'isAdmin', 'writers', 'approvers', 'brandManagers', 'coordinators', 'designers', 'stages'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        \Illuminate\Support\Facades\Gate::authorize('create-deliverable');
        
        $projects = Project::with('brand')->get();
        $selectedProjectId = $request->query('project_id');
        $parentId = $request->query('parent_id');
        $progressPercent = $request->query('progress_percent', 0);
        $flow = $request->query('flow');
        
        $parentTask = $parentId ? Deliverable::with('project.brand')->find($parentId) : null;
        $project = $selectedProjectId ? Project::with('brand')->find($selectedProjectId) : ($parentTask?->project ?? null);
        $workflowType = $project ? $project->workflow_type : ($parentTask?->project?->workflow_type ?? 'retainer');

        if ($flow === 'design' || ($parentTask && $parentTask->isDirectDesign())) {
            if (!\App\Services\FeatureManager::isDirectDesignEnabled()) {
                abort(403, 'Direct design feature is currently disabled.');
            }
            $projects = Project::with('brand')->get();
            $designers = \App\Models\User::where('role', 'Designer')->orderBy('name')->get();
            $coordinators = \App\Models\User::whereIn('role', ['Coordinator', 'Approver Coordinator', 'Operations Manager'])->orderBy('name')->get();
            if ($coordinators->isEmpty()) {
                $coordinators = \App\Models\User::where('role', 'Coordinator')->orderBy('name')->get();
            }
            $brandId = $project?->brand_id;
            $writers = $brandId ? \App\Models\User::whereIn('role', ['Writer', 'Assignee'])->whereHas('brands', fn($b) => $b->where('brands.id', $brandId))->orderBy('name')->get() : collect();
            if ($writers->isEmpty()) {
                $writers = \App\Models\User::whereIn('role', ['Writer', 'Assignee'])->orderBy('name')->get();
            }
            $subtaskTypes = \App\Models\SubtaskType::all();
            return view('deliverables.create_design', compact('projects', 'project', 'designers', 'writers', 'coordinators', 'selectedProjectId', 'parentId', 'parentTask', 'workflowType', 'subtaskTypes'));
        }

        $users = ($workflowType === 'retainer')
            ? \App\Models\User::where('role', 'Writer')->orderBy('name')->get()
            : \App\Models\User::whereIn('role', ['Writer', 'Designer', 'Assignee', 'Coordinator', 'Brand Manager', 'Operations Manager', 'Admin'])->orderBy('name')->get();

        $allUsers = \App\Models\User::whereIn('role', ['Writer', 'Designer', 'Assignee', 'Coordinator', 'Brand Manager', 'Operations Manager', 'Admin'])->orderBy('name')->get();

        $subtaskTypes = \App\Models\SubtaskType::all();
        
        return view('deliverables.create', compact('projects', 'project', 'users', 'allUsers', 'selectedProjectId', 'progressPercent', 'parentId', 'parentTask', 'workflowType', 'subtaskTypes'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreDeliverableRequest $request)
    {
        \Illuminate\Support\Facades\Gate::authorize('create-deliverable');

        $validated = $request->validated();

        foreach (['concept', 'caption', 'post_copy', 'description', 'notes'] as $cleanField) {
            if (isset($validated[$cleanField])) {
                $validated[$cleanField] = \App\Services\HtmlSanitizer::clean($validated[$cleanField]);
            }
        }
        if (!empty($validated['subtasks']) && is_array($validated['subtasks'])) {
            foreach ($validated['subtasks'] as &$subTaskItem) {
                foreach (['concept', 'caption', 'post_copy', 'description', 'notes'] as $cleanField) {
                    if (isset($subTaskItem[$cleanField])) {
                        $subTaskItem[$cleanField] = \App\Services\HtmlSanitizer::clean($subTaskItem[$cleanField]);
                    }
                }
            }
            unset($subTaskItem);
        }

        $subtasks = !empty($validated['subtasks']) ? $validated['subtasks'] : [];
        $parentId = $validated['parent_deliverable_id'] ?? null;
        $project = Project::find($validated['project_id']);
        $isCampaignOrPitch = $project && in_array($project->workflow_type, ['campaign', 'pitch']);
        if ($isCampaignOrPitch) {
            $parentId = null;
        }

        if (($validated['flow_type'] ?? null) === 'direct_design' || ($parentId && Deliverable::find($parentId)?->isDirectDesign())) {
            if (!\App\Services\FeatureManager::isDirectDesignEnabled()) {
                abort(403, 'Direct design feature is currently disabled.');
            }
            return $this->storeDirectDesignDeliverable($request, $validated, $project, $parentId, $subtasks);
        }

        // Auto-populate title from first subtask if omitted (e.g. Campaign/Pitch flow)
        if (empty($validated['title'])) {
            $firstSubTitle = !empty($subtasks[0]['title']) ? $subtasks[0]['title'] : null;
            $validated['title'] = $firstSubTitle ?: ($project ? $project->name . ' Deliverable' : 'Deliverable');
        }

        // Auto-assign writer/assignee from project or creator if omitted
        $creator = auth()->user();
        if (empty($validated['brand_manager_id'])) {
            if (in_array($creator->role, ['Brand Manager', 'Operations Manager'])) {
                $validated['brand_manager_id'] = $creator->id;
            } elseif ($project?->brand_manager_id && in_array($project->brandManager?->role, ['Brand Manager', 'Operations Manager'])) {
                $validated['brand_manager_id'] = $project->brand_manager_id;
            } else {
                $validated['brand_manager_id'] = $project?->brand?->members()->whereIn('role', ['Brand Manager', 'Operations Manager'])->first()?->id
                    ?? (in_array($creator->role, ['Admin', 'Owner']) ? $creator->id : ($project?->brand_manager_id ?? null));
            }
        }
        if (empty($validated['writer_id'])) {
            $validated['writer_id'] = $project?->writer_id ?? $creator->id;
            $u = \App\Models\User::find($validated['writer_id']);
            $validated['assignee_name'] = $u?->name ?? $creator->name;
        } else {
            $u = \App\Models\User::find($validated['writer_id']);
            $validated['assignee_name'] = $u?->name ?? 'Unassigned';
        }

        // Auto-assign deadline from subtask or project if omitted
        if (empty($validated['deadline'])) {
            $validated['deadline'] = !empty($subtasks[0]['deadline']) 
                ? $subtasks[0]['deadline'] 
                : ($project?->deadline ?? now()->addDays(7)->toDateString());
        }

        $validated['priority'] = $validated['priority'] ?? (!empty($subtasks[0]['priority']) ? $subtasks[0]['priority'] : 'Medium');

        // If creating a NEW deliverable and exactly 1 subtask is defined without a distinct batch title, consolidate into a standalone deliverable.
        // If the user specified a distinct batch title and subtask title, keep as a Batch parent + Subtask deliverable.
        $hasDistinctBatchTitle = !$isCampaignOrPitch && !empty($validated['title']) && !empty($subtasks[0]['title']) && trim(strtolower($validated['title'])) !== trim(strtolower($subtasks[0]['title']));
        if (!$parentId && count($subtasks) === 1 && !$hasDistinctBatchTitle) {
            $sub = $subtasks[0];
            $taskData = \Illuminate\Support\Arr::except($validated, ['subtasks', 'parent_deliverable_id']);
            
            // Map subtask fields to the main task
            // If the user specified a custom subtask title, use it. Otherwise, keep the main title.
            if (!empty($sub['title'])) {
                $taskData['title'] = $sub['title'];
            }
            $taskData['post_type'] = $sub['post_type'] ?? ($taskData['post_type'] ?? null);
            $conceptOrBrief        = $sub['concept'] ?? ($sub['notes'] ?? ($sub['brief'] ?? ($taskData['concept'] ?? ($taskData['notes'] ?? null))));
            $taskData['concept']   = $taskData['concept'] ?? $conceptOrBrief;
            $taskData['notes']     = $taskData['notes'] ?? $conceptOrBrief;
            $taskData['caption']   = $sub['caption'] ?? ($taskData['caption'] ?? null);
            $taskData['post_copy'] = $sub['post_copy'] ?? ($taskData['post_copy'] ?? null);
            $taskData['reference'] = !empty($sub['reference']) ? $sub['reference'] : ($validated['reference'] ?? null);
            $taskData['deadline']  = $sub['deadline'] ?? ($taskData['deadline'] ?? null);
            $taskData['priority']  = $sub['priority'] ?? ($taskData['priority'] ?? 'Medium');
            $project = Project::find($taskData['project_id']);
            if ($project && in_array($project->workflow_type, ['campaign', 'pitch'])) {
                $pType = strtolower(trim($taskData['post_type'] ?? ''));
                $isOutline = ($pType === 'outlines' || $pType === 'outline');
                if ($isOutline) {
                    $taskData['approval_stage'] = 'Coordinator';
                    $coordId = !empty($sub['coordinator_id']) 
                        ? $sub['coordinator_id'] 
                        : (!empty($taskData['coordinator_id']) 
                            ? $taskData['coordinator_id'] 
                            : (!empty($sub['writer_id']) ? $sub['writer_id'] : ($taskData['writer_id'] ?? $project->coordinator_id)));
                    $taskData['coordinator_id'] = $coordId;
                    $taskData['writer_id'] = null;
                    if ($coordId) {
                        $u = \App\Models\User::find($coordId);
                        if ($u) $taskData['assignee_name'] = $u->name;
                    }
                } else {
                    $taskData['approval_stage'] = Deliverable::OTHER_DELIVERABLE_STAGES[0];
                    if (!empty($sub['writer_id'])) {
                        $taskData['writer_id'] = $sub['writer_id'];
                        $u = \App\Models\User::find($sub['writer_id']);
                        if ($u) $taskData['assignee_name'] = $u->name;
                    }
                }
            } else {
                $taskData['approval_stage'] = Deliverable::STAGES[0];
                if (!empty($sub['writer_id'])) {
                    $taskData['writer_id'] = $sub['writer_id'];
                    $u = \App\Models\User::find($sub['writer_id']);
                    if ($u) $taskData['assignee_name'] = $u->name;
                }
            } 

            // Reference file(s) upload handling (from main form or subtask 0)
            $singleUploadedFiles = array_merge(
                $this->collectUploadedFiles($request->file('reference_files')),
                $this->collectUploadedFiles($request->file('reference_file')),
                $this->collectUploadedFiles($request->file('subtasks.0.reference_files')),
                $this->collectUploadedFiles($request->file('subtasks.0.reference_file'))
            );
            $uploadedRefUrls = $this->uploadReferenceFiles($singleUploadedFiles);
            if (!empty($uploadedRefUrls)) {
                $taskData['reference_file'] = count($uploadedRefUrls) === 1 ? $uploadedRefUrls[0] : json_encode($uploadedRefUrls);
                $taskData['reference_uploaded_by'] = auth()->id();
            } elseif (!empty($taskData['reference'])) {
                $taskData['reference_uploaded_by'] = auth()->id();
            }

            $singleTask = Deliverable::create(array_merge($taskData, ['created_by' => auth()->id()]));
            if ($project && in_array($project->workflow_type, ['campaign', 'pitch'])) {
                if ($singleTask->isOutline() && $singleTask->coordinator) {
                    try {
                        $singleTask->coordinator->notify(new \App\Notifications\DeliverableUpdated(
                            $singleTask,
                            "assigned you as coordinator for outline **{$singleTask->title}**",
                            'assignment',
                            auth()->user()
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Campaign deliverable store assignment notification error: ' . $e->getMessage());
                    }
                } elseif ($singleTask->writer) {
                    try {
                        $singleTask->writer->notify(new \App\Notifications\DeliverableUpdated(
                            $singleTask,
                            "assigned you to deliverable **{$singleTask->title}**",
                            'assignment',
                            auth()->user()
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Campaign deliverable store assignment notification error: ' . $e->getMessage());
                    }
                }
            }
            return redirect()->route('projects.show', $singleTask->project_id)->with('success', 'Deliverable created.');
        }

        // Standard logic for 0 or 2+ subtasks, or adding to existing parent
        $parentData = \Illuminate\Support\Arr::except($validated, ['subtasks']);
        $parentData['priority'] = $parentData['priority'] ?? 'Medium';
        if (!empty($parentData['notes']) && empty($parentData['concept'])) {
            $parentData['concept'] = $parentData['notes'];
        } elseif (!empty($parentData['concept']) && empty($parentData['notes'])) {
            $parentData['notes'] = $parentData['concept'];
        }
        if ($project && in_array($project->workflow_type, ['campaign', 'pitch'])) {
            $pType = strtolower(trim($parentData['post_type'] ?? ''));
            $isOutline = ($pType === 'outlines' || $pType === 'outline');
            if (empty($parentData['approval_stage']) || in_array($parentData['approval_stage'], ['Writer', 'Assign', 'Assignee'])) {
                $parentData['approval_stage'] = $isOutline
                    ? 'Coordinator'
                    : Deliverable::OTHER_DELIVERABLE_STAGES[0];
            }
            if ($isOutline) {
                $coordId = !empty($parentData['coordinator_id']) 
                    ? $parentData['coordinator_id'] 
                    : ($parentData['writer_id'] ?? $project->coordinator_id);
                $parentData['coordinator_id'] = $coordId;
                $parentData['writer_id'] = null;
                if ($coordId) {
                    $u = \App\Models\User::find($coordId);
                    if ($u) $parentData['assignee_name'] = $u->name;
                }
            }
        } else {
            if (empty($parentData['approval_stage'])) {
                $parentData['approval_stage'] = Deliverable::STAGES[0];
            }
        }
        
        $parentUploadedFiles = array_merge(
            $this->collectUploadedFiles($request->file('reference_files')),
            $this->collectUploadedFiles($request->file('reference_file'))
        );
        $parentRefUrls = $this->uploadReferenceFiles($parentUploadedFiles);
        if (!empty($parentRefUrls)) {
            $parentData['reference_file'] = count($parentRefUrls) === 1 ? $parentRefUrls[0] : json_encode($parentRefUrls);
            $parentData['reference_uploaded_by'] = auth()->id();
        } elseif (!empty($parentData['reference'])) {
            $parentData['reference_uploaded_by'] = auth()->id();
        }

        if ($parentId) {
            $parentTask = Deliverable::findOrFail($parentId);
        } else {
            $parentTask = Deliverable::create(array_merge($parentData, ['created_by' => auth()->id()]));
            if ($project && in_array($project->workflow_type, ['campaign', 'pitch']) && empty($subtasks)) {
                if ($parentTask->isOutline() && $parentTask->coordinator) {
                    try {
                        $parentTask->coordinator->notify(new \App\Notifications\DeliverableUpdated(
                            $parentTask,
                            "assigned you as coordinator for outline **{$parentTask->title}**",
                            'assignment',
                            auth()->user()
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Campaign deliverable store assignment notification error: ' . $e->getMessage());
                    }
                } elseif ($parentTask->writer) {
                    try {
                        $parentTask->writer->notify(new \App\Notifications\DeliverableUpdated(
                            $parentTask,
                            "assigned you to deliverable **{$parentTask->title}**",
                            'assignment',
                            auth()->user()
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Campaign deliverable store assignment notification error: ' . $e->getMessage());
                    }
                }
            }
        }

        if (!empty($subtasks)) {
            $existingCount = $parentTask->subtasks()->count();
            foreach ($subtasks as $index => $sub) {
                $writerId = $sub['writer_id'] ?? $parentTask->writer_id;
                $writerName = 'Unassigned';
                
                if ($writerId) {
                    $u = \App\Models\User::find($writerId);
                    if ($u) $writerName = $u->name;
                }

                $subTitle = !empty($sub['title']) 
                            ? $sub['title'] 
                            : $parentTask->title . ' - Subtask ' . ($existingCount + $index + 1);

                $subUploadedFiles = array_merge(
                    $this->collectUploadedFiles($request->file("subtasks.{$index}.reference_files")),
                    $this->collectUploadedFiles($request->file("subtasks.{$index}.reference_file"))
                );
                $subRefUrls = $this->uploadReferenceFiles($subUploadedFiles);
                $refFile = null;
                $refUploadedBy = null;
                if (!empty($subRefUrls)) {
                    $refFile = count($subRefUrls) === 1 ? $subRefUrls[0] : json_encode($subRefUrls);
                    $refUploadedBy = auth()->id();
                } elseif (!empty($sub['reference'])) {
                    $refUploadedBy = auth()->id();
                }

                $isSubOutline = ($parentTask->project && in_array($parentTask->project->workflow_type, ['campaign', 'pitch']) && (strtolower(trim($sub['post_type'] ?? ($parentTask->post_type ?? ''))) === 'outlines' || strtolower(trim($sub['post_type'] ?? ($parentTask->post_type ?? ''))) === 'outline'));
                $subCoordId = $isSubOutline ? ($writerId ?: $parentTask->project->coordinator_id) : null;
                $subCoordName = $subCoordId ? (\App\Models\User::find($subCoordId)?->name ?? 'Coordinator') : null;

                $subDeliverable = Deliverable::create([
                    'parent_deliverable_id' => $parentTask->id,
                    'project_id' => $parentTask->project_id,
                    'created_by' => auth()->id(),
                    'title' => $subTitle,
                    'status' => 'To Do',
                    'task_type' => 'Deliverable',
                    'progress_percent' => 0,
                    'post_type' => $sub['post_type'] ?? null,
                    'concept' => $sub['concept'] ?? ($sub['brief'] ?? null),
                    'notes' => $sub['notes'] ?? ($sub['brief'] ?? null),
                    'caption' => $sub['caption'] ?? null,
                    'post_copy' => $sub['post_copy'] ?? null,
                    'reference' => $sub['reference'] ?? null,
                    'reference_file' => $refFile,
                    'reference_uploaded_by' => $refUploadedBy,
                    'deadline' => $sub['deadline'] ?? $parentTask->deadline,
                    'priority' => $sub['priority'] ?? ($parentTask->priority ?? 'Medium'),
                    'approval_stage' => ($parentTask->project && in_array($parentTask->project->workflow_type, ['campaign', 'pitch']))
                        ? ($isSubOutline ? 'Coordinator' : Deliverable::OTHER_DELIVERABLE_STAGES[0])
                        : Deliverable::STAGES[0],
                    'coordinator_id' => $subCoordId,
                    'writer_id' => $isSubOutline ? null : $writerId,
                    'assignee_name' => $isSubOutline ? ($subCoordName ?: 'Coordinator') : $writerName,
                    'brand_manager_id' => $parentTask->brand_manager_id,
                    'revisions' => 0,
                ]);

                if ($parentTask->project && in_array($parentTask->project->workflow_type, ['campaign', 'pitch'])) {
                    if ($isSubOutline && $subDeliverable->coordinator) {
                        try {
                            $subDeliverable->coordinator->notify(new \App\Notifications\DeliverableUpdated(
                                $subDeliverable,
                                "assigned you as coordinator for outline **{$subDeliverable->title}**",
                                'assignment',
                                auth()->user()
                            ));
                        } catch (\Throwable $e) {}
                    } elseif ($subDeliverable->writer) {
                        try {
                            $subDeliverable->writer->notify(new \App\Notifications\DeliverableUpdated(
                                $subDeliverable,
                                "assigned you to deliverable **{$subDeliverable->title}**",
                                'assignment',
                                auth()->user()
                            ));
                        } catch (\Throwable $e) {}
                    }
                }
            }
        }

        return redirect()->route('projects.show', $parentTask->project_id)->with('success', 'Deliverables created.');
    }

    /**
     * Store Direct Design deliverable or batch (Manager -> Designer -> Manager Review -> Closed).
     */
    private function storeDirectDesignDeliverable(StoreDeliverableRequest $request, array $validated, ?Project $project, ?int $parentId, array $subtasks)
    {
        $creator = auth()->user();
        $creationMode = $request->input('creation_mode');
        $isBatch = ($creationMode === 'batch' || (!empty($subtasks) && $creationMode !== 'single'));

        // Fast Track batches do NOT assign a designer to the parent batch; designers are assigned strictly to individual deliverables
        $batchDesignerFallback = $validated['designer_id'] ?? null;
        $batchWriterFallback = $validated['writer_id'] ?? ($project?->writer_id ?? null);
        $designerId = $isBatch ? null : ($validated['designer_id'] ?? null);
        $writerId = $isBatch ? $batchWriterFallback : ($validated['writer_id'] ?? ($project?->writer_id ?? null));
        $designerUser = $designerId ? User::find($designerId) : null;
        $designerName = $designerUser?->name ?? ($isBatch ? null : 'Unassigned');

        // Coordinator resolution (Direct Design starts at Coordinator stage)
        $coordinatorId = $validated['coordinator_id'] ?? ($project?->coordinator_id ?? null);
        if (!$coordinatorId && in_array($creator->role, ['Coordinator', 'Approver Coordinator'])) {
            $coordinatorId = $creator->id;
        }
        if (!$coordinatorId) {
            $coordinatorId = $project?->brand?->members()->whereIn('role', ['Coordinator', 'Approver Coordinator'])->first()?->id
                ?? User::whereIn('role', ['Coordinator', 'Approver Coordinator'])->first()?->id;
        }
        $coordUser = $coordinatorId ? User::find($coordinatorId) : null;
        $coordName = $coordUser?->name ?? 'Unassigned';

        if (in_array($creator->role, ['Brand Manager', 'Operations Manager'])) {
            $brandManagerId = $creator->id;
        } elseif ($project?->brand_manager_id && in_array($project->brandManager?->role, ['Brand Manager', 'Operations Manager'])) {
            $brandManagerId = $project->brand_manager_id;
        } else {
            $brandManagerId = $project?->brand?->members()->whereIn('role', ['Brand Manager', 'Operations Manager'])->first()?->id
                ?? (in_array($creator->role, ['Admin', 'Owner']) ? $creator->id : ($project?->brand_manager_id ?? $creator->id));
        }

        // Auto-populate title if omitted
        if (empty($validated['title'])) {
            $firstSubTitle = !empty($subtasks[0]['title']) ? $subtasks[0]['title'] : null;
            $validated['title'] = $firstSubTitle ?: ($project ? $project->name . ' Fast Track Deliverable' : 'Fast Track Deliverable');
        }

        $taskData = Arr::except($validated, ['subtasks', 'parent_deliverable_id']);
        $taskData['flow_type'] = 'direct_design';
        $taskData['approval_stage'] = 'Coordinator';
        $taskData['status'] = 'To Do';
        $taskData['progress_percent'] = 10;
        $taskData['brand_manager_id'] = $brandManagerId;
        $taskData['coordinator_id'] = $coordinatorId;
        $taskData['designer_id'] = $designerId;
        $taskData['writer_id'] = $writerId;
        $taskData['assignee_name'] = $coordName;
        $taskData['revisions'] = 0;
        $taskData['priority'] = $taskData['priority'] ?? 'Medium';
        $taskData['task_type'] = $taskData['task_type'] ?? 'Deliverable';
        $finalDeadline = !empty($validated['deadline']) ? $validated['deadline'] : (!empty($validated['designer_deadline']) ? $validated['designer_deadline'] : null);
        $taskData['deadline'] = $finalDeadline;
        $taskData['designer_deadline'] = $finalDeadline;

        // Ensure concept and notes are synchronized on taskData
        $mainBrief = !empty($taskData['concept']) ? $taskData['concept'] : (!empty($taskData['notes']) ? $taskData['notes'] : (!empty($taskData['description']) ? $taskData['description'] : null));
        $taskData['concept'] = $mainBrief;
        $taskData['notes']   = $mainBrief;

        // If creating a NEW deliverable and exactly 1 subtask is defined without a distinct batch title in batch mode, consolidate into a single standalone deliverable.
        $hasDistinctBatchTitle = !empty($taskData['title']) && !empty($subtasks[0]['title']) && trim(strtolower($taskData['title'])) !== trim(strtolower($subtasks[0]['title']));
        if ($creationMode !== 'single' && !$parentId && count($subtasks) === 1 && !$hasDistinctBatchTitle) {
            $sub = $subtasks[0];
            if (!empty($sub['title'])) $taskData['title'] = $sub['title'];
            $taskData['post_type'] = !empty($sub['post_type']) ? $sub['post_type'] : ($taskData['post_type'] ?? 'Graphic');
            $subConcept = !empty($sub['concept']) ? $sub['concept'] : (!empty($sub['notes']) ? $sub['notes'] : (!empty($sub['brief']) ? $sub['brief'] : null));
            if ($subConcept) {
                $taskData['concept'] = $subConcept;
                $taskData['notes']   = $subConcept;
            }
            $taskData['reference'] = $sub['reference'] ?? ($taskData['reference'] ?? null);
            $singleDesignerId = !empty($sub['designer_id']) ? $sub['designer_id'] : $batchDesignerFallback;
            if ($singleDesignerId) {
                $taskData['designer_id'] = $singleDesignerId;
                $d = User::find($singleDesignerId);
                if ($d) $taskData['assignee_name'] = $d->name;
            }
            $singleWriterId = !empty($sub['writer_id']) ? $sub['writer_id'] : $batchWriterFallback;
            if ($singleWriterId) {
                $taskData['writer_id'] = $singleWriterId;
            }
            $subDeadline = !empty($sub['deadline']) ? $sub['deadline'] : (!empty($sub['designer_deadline']) ? $sub['designer_deadline'] : $taskData['deadline']);
            if ($subDeadline) {
                $taskData['designer_deadline'] = $subDeadline;
                $taskData['deadline'] = $subDeadline;
            }
            // Reference file(s) upload handling (from main form or subtask 0)
            $singleUploadedFiles = array_merge(
                $this->collectUploadedFiles($request->file('reference_files')),
                $this->collectUploadedFiles($request->file('reference_file')),
                $this->collectUploadedFiles($request->file('subtasks.0.reference_files')),
                $this->collectUploadedFiles($request->file('subtasks.0.reference_file'))
            );
            $uploadedRefUrls = $this->uploadReferenceFiles($singleUploadedFiles);
            if (!empty($uploadedRefUrls)) {
                $taskData['reference_file'] = count($uploadedRefUrls) === 1 ? $uploadedRefUrls[0] : json_encode($uploadedRefUrls);
                $taskData['reference_uploaded_by'] = auth()->id();
            }

            // Reference URLs handling
            $urlsInput = $request->input('reference_urls') ?? ($sub['reference_urls'] ?? null);
            $normRef = $this->normalizeReferenceUrls($urlsInput, $taskData['reference'] ?? ($sub['reference'] ?? null));
            if (!empty($normRef)) {
                $taskData['reference'] = $normRef;
                $taskData['reference_uploaded_by'] = auth()->id();
            }

            $singleTask = Deliverable::create(array_merge($taskData, ['created_by' => auth()->id()]));
            return redirect()->route('projects.show', $singleTask->project_id)->with('success', 'Fast track deliverable created and assigned to designer.');
        }

        // Parent deliverable + subtasks or adding to existing parent
        $parentUploadedFiles = array_merge(
            $this->collectUploadedFiles($request->file('reference_files')),
            $this->collectUploadedFiles($request->file('reference_file'))
        );
        $parentRefUrls = $this->uploadReferenceFiles($parentUploadedFiles);
        if (!empty($parentRefUrls)) {
            $taskData['reference_file'] = count($parentRefUrls) === 1 ? $parentRefUrls[0] : json_encode($parentRefUrls);
            $taskData['reference_uploaded_by'] = auth()->id();
        }
        $parentNormRef = $this->normalizeReferenceUrls($request->input('reference_urls'), $taskData['reference'] ?? null);
        if (!empty($parentNormRef)) {
            $taskData['reference'] = $parentNormRef;
            $taskData['reference_uploaded_by'] = auth()->id();
        }

        if ($parentId) {
            $parentTask = Deliverable::findOrFail($parentId);
        } else {
            // For a batch deliverable (when subtasks exist and mode is batch), ensure NO designer on the parent batch
            if (!empty($subtasks) && $creationMode !== 'single') {
                $taskData['designer_id'] = null;
                $taskData['assignee_name'] = null;
            }
            $parentTask = Deliverable::create($taskData);
        }

        if (!empty($subtasks) && $creationMode !== 'single') {
            $existingCount = $parentTask->subtasks()->count();
            foreach ($subtasks as $index => $sub) {
                $subDesignerId = $sub['designer_id'] ?? $batchDesignerFallback;
                $subDesignerName = 'Unassigned';
                if ($subDesignerId) {
                    $d = User::find($subDesignerId);
                    if ($d) $subDesignerName = $d->name;
                }

                $subTitle = !empty($sub['title']) 
                    ? $sub['title'] 
                    : $parentTask->title . ' - Design ' . ($existingCount + $index + 1);

                $subUploadedFiles = array_merge(
                    $this->collectUploadedFiles($request->file("subtasks.{$index}.reference_files")),
                    $this->collectUploadedFiles($request->file("subtasks.{$index}.reference_file"))
                );
                $subRefUrls = $this->uploadReferenceFiles($subUploadedFiles);
                $refFile = null;
                $refUploadedBy = null;
                if (!empty($subRefUrls)) {
                    $refFile = count($subRefUrls) === 1 ? $subRefUrls[0] : json_encode($subRefUrls);
                    $refUploadedBy = auth()->id();
                }

                $subNormUrls = $this->normalizeReferenceUrls($sub['reference_urls'] ?? null, $sub['reference'] ?? null);
                if (!empty($subNormUrls)) {
                    $refUploadedBy = auth()->id();
                }

                $subBrief = !empty($sub['concept']) ? $sub['concept'] : (!empty($sub['notes']) ? $sub['notes'] : (!empty($sub['brief']) ? $sub['brief'] : $mainBrief));

                $subDeadline = !empty($sub['deadline']) ? $sub['deadline'] : (!empty($sub['designer_deadline']) ? $sub['designer_deadline'] : ($parentTask->deadline ?? $parentTask->designer_deadline));

                $subCoordinatorId = !empty($sub['coordinator_id']) ? $sub['coordinator_id'] : $coordinatorId;
                Deliverable::create([
                    'parent_deliverable_id' => $parentTask->id,
                    'project_id'            => $parentTask->project_id,
                    'flow_type'             => 'direct_design',
                    'title'                 => $subTitle,
                    'status'                => 'To Do',
                    'task_type'             => 'Deliverable',
                    'progress_percent'      => 10,
                    'approval_stage'        => 'Coordinator',
                    'post_type'             => $sub['post_type'] ?? 'Graphic',
                    'concept'               => $subBrief,
                    'notes'                 => $subBrief,
                    'reference'             => $subNormUrls,
                    'reference_file'        => $refFile,
                    'reference_uploaded_by' => $refUploadedBy,
                    'deadline'              => $subDeadline,
                    'designer_deadline'     => $subDeadline,
                    'priority'              => $sub['priority'] ?? ($parentTask->priority ?? 'Medium'),
                    'coordinator_id'        => $subCoordinatorId,
                    'designer_id'           => $subDesignerId,
                    'writer_id'             => $sub['writer_id'] ?? $batchWriterFallback,
                    'brand_manager_id'      => $parentTask->brand_manager_id,
                    'assignee_name'         => $coordName,
                    'revisions'             => 0,
                ]);
            }
        }

        // Notify assigned coordinator
        if ($parentTask->coordinator) {
            try {
                $parentTask->coordinator->notify(new \App\Notifications\DeliverableUpdated(
                    $parentTask,
                    "assigned you as coordinator for direct design deliverable **{$parentTask->title}**",
                    'assignment',
                    $creator
                ));
            } catch (\Throwable $e) {}
        }

        return redirect()->route('projects.show', $parentTask->project_id)->with('success', 'Fast track deliverable created and assigned to coordinator.');
    }


    public function showBatch(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        if ($deliverable->parent_deliverable_id) abort(404);

        $deliverable->load([
            'project.brand',
            'writer', 'approver', 'brandManager', 'coordinator', 'designer',
            'subtasks' => function ($query) {
                $query->orderByRaw("CASE
                    WHEN priority = 'High Priority' THEN 1
                    WHEN priority = 'Medium' THEN 2
                    WHEN priority = 'Low Priority' THEN 3
                    ELSE 4 END")
                ->orderBy('deadline', 'asc');
            },
            'subtasks.writer', 'subtasks.approver', 'subtasks.brandManager',
            'subtasks.coordinator', 'subtasks.designer',
            'subtasks.revisionsHistory.user',
            'subtasks.revisionsHistory.fixedByUser',
            'subtasks.approvalsHistory.user',
        ]);

        $allSubtaskTypes = \App\Models\SubtaskType::all();

        return view('deliverables.batch', compact('deliverable', 'allSubtaskTypes'));
    }

    public function addToBatch(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if (!$user) abort(401);
        if ($deliverable->parent_deliverable_id) abort(403); // must be a parent

        $postType = $request->input('post_type');
        if (empty($postType)) {
            $postType = $deliverable->post_type ?? $deliverable->title;
        }

        $isDirectDesign = $deliverable->isDirectDesign();
        if ($isDirectDesign && !\App\Services\FeatureManager::isDirectDesignEnabled()) {
            abort(403, 'Direct design feature is currently disabled.');
        }
        $project = $deliverable->project;
        $pType = strtolower(trim($postType ?? ''));
        if ($isDirectDesign) {
            $firstStage = 'Designer';
        } else {
            $firstStage = in_array($project?->workflow_type, ['campaign', 'pitch'])
                ? (($pType === 'outlines' || $pType === 'outline') ? 'Assignee' : Deliverable::OTHER_DELIVERABLE_STAGES[0])
                : Deliverable::STAGES[0];
        }

        $title = $request->input('title');
        if (empty($title)) {
            $siblingCount = $deliverable->subtasks()->where('post_type', $postType)->count();
            $title = $postType . ' ' . ($siblingCount + 1);
        }

        Deliverable::create([
            'project_id'            => $deliverable->project_id,
            'parent_deliverable_id' => $deliverable->id,
            'flow_type'             => $isDirectDesign ? 'direct_design' : null,
            'title'                 => $title,
            'post_type'             => $postType,
            'status'                => 'To Do',
            'task_type'             => 'Deliverable',
            'approval_stage'        => $firstStage,
            'priority'              => $deliverable->priority ?? 'Medium',
            'progress_percent'      => $isDirectDesign ? 20 : 0,
            'revisions'             => 0,
            'deadline'              => $deliverable->deadline,
            'designer_deadline'     => $deliverable->designer_deadline,
            'writer_id'             => $deliverable->writer_id,
            'approver_id'           => $deliverable->approver_id,
            'brand_manager_id'      => $deliverable->brand_manager_id,
            'coordinator_id'        => $deliverable->coordinator_id,
            'designer_id'           => $deliverable->designer_id,
            'assignee_name'         => $isDirectDesign ? ($deliverable->designer?->name ?? 'Unassigned') : ($deliverable->writer?->name ?? 'Unassigned'),
        ]);

        return redirect()->back()->with('success', 'Deliverable added to batch.');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Deliverable $deliverable)
    {
        $user = auth()->user();
        if ($deliverable->isDirectDesign()) {
            $isAssigned = ($deliverable->designer_id && $user->id == $deliverable->designer_id) ||
                          ($deliverable->brand_manager_id && $user->id == $deliverable->brand_manager_id) ||
                          $user->isAdmin() ||
                          in_array($user->role, ['Brand Manager', 'Operations Manager']);
            if (!$isAssigned) abort(403, 'Direct design deliverables can only be edited by the assigned designer or manager.');
        } elseif ($deliverable->isOtherDeliverable()) {
            $assignedUserId = $deliverable->writer_id ?: ($deliverable->designer_id ?: ($deliverable->coordinator_id ?: null));
            $hasAssignee = !empty($assignedUserId);
            $isAdmin = $user && ($user->isAdmin() || in_array($user->role, ['Admin', 'Owner', 'Operations Manager']));
            $isAssignedPerson = ($assignedUserId && (int)$user->id === (int)$assignedUserId) ||
                                ($deliverable->assignee_name && $deliverable->assignee_name === $user->name);

            if ($hasAssignee) {
                // Once assigned to a person, only assigned person and admin have accessibility to make changes
                $isAssigned = $isAdmin || $isAssignedPerson;
            } else {
                $isAssigned = $isAdmin ||
                              ($deliverable->brand_manager_id && $user->id == $deliverable->brand_manager_id) ||
                              ($deliverable->project && $user->id == $deliverable->project->brand_manager_id) ||
                              $deliverable->canUserRemoveReference($user) ||
                              in_array($user->role, ['Brand Manager', 'Operations Manager']);
            }
            if (!$isAssigned) abort(403, 'Once a deliverable is assigned, only the assigned person and administrators can make changes to it.');
        } else {
            if (!$user->isAdmin() && $user->role !== 'Brand Manager' && $user->role !== 'Writer') abort(403);
        }
        $projects = Project::all();
        $workflowType = $deliverable->project ? $deliverable->project->workflow_type : 'retainer';
        $users = ($workflowType === 'retainer')
            ? \App\Models\User::where('role', 'Writer')->orderBy('name')->get()
            : \App\Models\User::whereIn('role', ['Writer', 'Designer', 'Assignee', 'Coordinator', 'Brand Manager', 'Operations Manager', 'Admin'])->orderBy('name')->get();
        if ($deliverable->writer && !$users->contains('id', $deliverable->writer_id)) {
            $users->push($deliverable->writer);
        }
        $allUsers = \App\Models\User::whereIn('role', ['Writer', 'Designer', 'Assignee', 'Coordinator', 'Brand Manager', 'Operations Manager', 'Admin'])->orderBy('name')->get();
        if ($deliverable->writer && !$allUsers->contains('id', $deliverable->writer_id)) {
            $allUsers->push($deliverable->writer);
        }
        $approvers = \App\Models\User::whereIn('role', ['Approver', 'Approver Coordinator', 'Admin'])->get();
        $subtaskTypes = \App\Models\SubtaskType::all();
        return view('deliverables.edit', compact('deliverable', 'projects', 'users', 'allUsers', 'approvers', 'subtaskTypes'));
    }

    public function update(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if ($deliverable->isDirectDesign()) {
            $isAssigned = ($deliverable->designer_id && $user->id == $deliverable->designer_id) ||
                          ($deliverable->brand_manager_id && $user->id == $deliverable->brand_manager_id) ||
                          $user->isAdmin() ||
                          in_array($user->role, ['Brand Manager', 'Operations Manager']);
            if (!$isAssigned) abort(403, 'Direct design deliverables can only be edited by the assigned designer or manager.');
        } elseif ($deliverable->isOtherDeliverable()) {
            $assignedUserId = $deliverable->writer_id ?: ($deliverable->designer_id ?: ($deliverable->coordinator_id ?: null));
            $hasAssignee = !empty($assignedUserId);
            $isAdmin = $user && ($user->isAdmin() || in_array($user->role, ['Admin', 'Owner', 'Operations Manager']));
            $isAssignedPerson = ($assignedUserId && (int)$user->id === (int)$assignedUserId) ||
                                ($deliverable->assignee_name && $deliverable->assignee_name === $user->name);

            if ($hasAssignee) {
                // Once assigned to a person, only assigned person and admin have accessibility to make changes
                $isAssigned = $isAdmin || $isAssignedPerson;
            } else {
                $isAssigned = $isAdmin ||
                              ($deliverable->brand_manager_id && $user->id == $deliverable->brand_manager_id) ||
                              ($deliverable->project && $user->id == $deliverable->project->brand_manager_id) ||
                              $deliverable->canUserRemoveReference($user) ||
                              in_array($user->role, ['Brand Manager', 'Operations Manager']);
            }
            if (!$isAssigned) abort(403, 'Once a deliverable is assigned, only the assigned person and administrators can make changes to it.');
        } else {
            if (!$user->isAdmin() && $user->role !== 'Brand Manager' && $user->role !== 'Writer') abort(403);
        }
        if ($request->has('toggle_status')) {
            // Manual toggle disabled as per new workflow-locked requirement
            return response()->json(['success' => false, 'message' => 'Manual completion disabled. Use the workflow stages instead.']);
        }

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'status' => 'required|string',
            'priority' => 'required|string',
            'assignee_name' => 'nullable|string',
            'deadline' => 'nullable|date',
            'task_type' => 'required|string',
            'progress_percent' => 'required|integer',
            'post_type' => 'nullable|string',
            'concept' => 'nullable|string',
            'caption' => 'nullable|string',
            'post_copy' => 'nullable|string',
            'reference' => 'nullable|string',
            'reference_file' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,webm,pdf,doc,docx,ppt,pptx,txt,zip|max:512000',
            'reference_files' => 'nullable|array',
            'reference_files.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,mp4,mov,avi,webm,pdf,doc,docx,ppt,pptx,txt,zip|max:512000',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'approver_id' => 'nullable|exists:users,id',
            'writer_id' => 'nullable|exists:users,id',
            'approval_stage' => 'nullable|string',
            'final_designs' => 'nullable|string',
            'revisions' => 'nullable|integer',
            'is_ready' => 'nullable|boolean',
        ]);

        foreach (['concept', 'caption', 'post_copy', 'description', 'notes'] as $cleanField) {
            if (isset($validated[$cleanField])) {
                $validated[$cleanField] = \App\Services\HtmlSanitizer::clean($validated[$cleanField]);
            }
        }

        if ($request->has('writer_id')) {
            $writerId = $request->input('writer_id');
            $validated['writer_id'] = $writerId;
            if ($writerId) {
                $u = \App\Models\User::find($writerId);
                $validated['assignee_name'] = $u ? $u->name : 'Unassigned';
            } else {
                $validated['assignee_name'] = 'Unassigned';
            }
        }

        if ($deliverable->isOtherDeliverable() && !$deliverable->canUserRemoveReference($user)) {
            unset($validated['concept'], $validated['notes'], $validated['reference'], $validated['reference_file']);
        }

        if ($request->boolean('delete_reference_file')) {
            if (!$deliverable->canUserRemoveReference()) {
                abort(403, 'Unauthorized action: only the person who uploaded this reference can remove it.');
            }
            $validated['reference_file'] = null;
            if (empty($deliverable->reference)) {
                $validated['reference_uploaded_by'] = null;
            }
        } elseif ($request->hasFile('reference_file')) {
            if (!$deliverable->canUserRemoveReference()) {
                abort(403, 'Unauthorized action: only the person who created this deliverable can upload reference files.');
            }
            $validated['reference_file'] = $this->moveUploadedFile($request->file('reference_file'), 'references');
            $validated['reference_uploaded_by'] = auth()->id();
        }

        if ($request->has('reference') && !empty($request->reference) && $request->reference !== $deliverable->reference) {
            $validated['reference_uploaded_by'] = auth()->id();
        }

        $oldStage = $deliverable->approval_stage;
        $previousWriterId = $deliverable->writer_id;
        $deliverable->update($validated);

        if ($deliverable->project && in_array($deliverable->project->workflow_type, ['campaign', 'pitch'])) {
            if (!empty($validated['writer_id']) && $validated['writer_id'] != $previousWriterId) {
                $newAssignee = User::find($validated['writer_id']);
                if ($newAssignee) {
                    try {
                        $newAssignee->notify(new \App\Notifications\DeliverableUpdated(
                            $deliverable,
                            "assigned you to deliverable **{$deliverable->title}**",
                            'assignment',
                            auth()->user()
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Campaign deliverable update assignment notification error: ' . $e->getMessage());
                    }
                }
            }
        }

        if (isset($validated['approval_stage']) && $validated['approval_stage'] !== $oldStage) {
            $deliverable->notifyStageChange($oldStage, $validated['approval_stage'], auth()->user());
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Deliverable updated successfully.']);
        }

        return redirect()->back()->with('success', 'Deliverable updated successfully.');
    }

    public function updatePriority(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !in_array($user->role, ['Brand Manager', 'Writer', 'Approver', 'Approver Coordinator', 'Coordinator'])) abort(403);

        $validated = $request->validate([
            'priority' => 'required|string|in:High Priority,Medium,Low Priority'
        ]);

        $deliverable->update($validated);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Priority updated successfully.']);
        }
        return back()->with('success', 'Priority updated.');
    }

    public function updateClientStatus(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && $user->role !== 'Brand Manager') abort(403);

        $validated = $request->validate([
            'client_status' => 'nullable|string|in:Not Sent,Sent,Sent to Client,Waiting for Feedback,Client Approved,Client Revisions'
        ]);

        $deliverable->update(['client_status' => $validated['client_status'] === 'Not Sent' ? null : $validated['client_status']]);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Client status updated successfully.']);
        }

        return redirect()->back()->with('success', 'Priority updated.');
    }

    public function reassignDesigner(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if (!$user || !$user->canReassign()) {
            abort(403, 'Unauthorized. Only coordinators and managerial roles can reassign deliverable team members.');
        }

        $isDirectDesign = $deliverable->isDirectDesign();
        $isPreDesigner = $isDirectDesign 
            ? ($deliverable->approval_stage === 'Coordinator')
            : in_array($deliverable->approval_stage, ['Writer', 'Assignee', 'Assign', 'Approver', 'Further Approver', 'Brand Manager', 'Coordinator']);

        if ($isPreDesigner) {
            return response()->json([
                'success' => false, 
                'message' => 'Designers can only be reassigned after stage 5 (Coordinator).'
            ], 422);
        }

        $validated = $request->validate([
            'designer_id' => 'required|exists:users,id',
            'designer_deadline' => 'nullable|date',
            'reason' => 'nullable|string|max:500',
            'reassign_subtasks' => 'nullable|boolean',
        ]);

        $oldDesignerId = $deliverable->designer_id;
        $newDesignerId = $validated['designer_id'];

        if ($oldDesignerId == $newDesignerId) {
            return response()->json(['success' => false, 'message' => 'Same designer selected.'], 422);
        }

        // Log the reassignment
        DeliverableReassignment::create([
            'deliverable_id' => $deliverable->id,
            'role' => 'designer',
            'from_user_id' => $oldDesignerId,
            'to_user_id' => $newDesignerId,
            'reassigned_by_user_id' => $user->id,
            'reason' => $validated['reason'] ?? null,
        ]);

        // Update the deliverable
        $updatePayload = ['designer_id' => $newDesignerId];
        if (array_key_exists('designer_deadline', $validated)) {
            $updatePayload['designer_deadline'] = $validated['designer_deadline'] ?: null;
            if ($deliverable->isDirectDesign()) {
                $updatePayload['deadline'] = $validated['designer_deadline'] ?: null;
            }
        }
        $deliverable->update($updatePayload);

        // Batch subtasks if requested
        if ($request->boolean('reassign_subtasks') && $deliverable->subtasks()->count() > 0) {
            foreach ($deliverable->subtasks as $subtask) {
                if ($subtask->designer_id != $newDesignerId) {
                    DeliverableReassignment::create([
                        'deliverable_id' => $subtask->id,
                        'role' => 'designer',
                        'from_user_id' => $subtask->designer_id,
                        'to_user_id' => $newDesignerId,
                        'reassigned_by_user_id' => $user->id,
                        'reason' => ($validated['reason'] ?? '') ? ($validated['reason'] . ' (Subtask)') : 'Batch subtask reassignment',
                    ]);
                    $subtaskUpdate = ['designer_id' => $newDesignerId];
                    if (array_key_exists('designer_deadline', $validated)) {
                        $subtaskUpdate['designer_deadline'] = $validated['designer_deadline'] ?: null;
                    }
                    $subtask->update($subtaskUpdate);
                }
            }
        }

        // Notify the new designer
        $newDesigner = User::find($newDesignerId);
        if ($newDesigner) {
            try {
                $newDesigner->notify(new DeliverableUpdated(
                    $deliverable,
                    "reassigned the deliverable to you (Designer)",
                    'reassignment',
                    $user
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send DeliverableUpdated notification: ' . $e->getMessage());
            }
        }

        $fromName = $oldDesignerId ? User::find($oldDesignerId)?->name : 'Unassigned';
        $toName = $newDesigner?->name ?? 'Unknown';

        return response()->json([
            'success' => true,
            'message' => "Reassigned designer from {$fromName} to {$toName}.",
            'designer_name' => $toName
        ]);
    }

    public function reassignWriter(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        $isCampaignOrPitch = $deliverable->project && in_array($deliverable->project->workflow_type, ['campaign', 'pitch']);

        if ($isCampaignOrPitch) {
            $role = strtolower(trim((string) ($user?->role ?? '')));
            $isApprover = in_array($role, ['approver', 'approver coordinator'])
                || ((int) $deliverable->approver_id === (int) $user?->id)
                || ($deliverable->project && (int) $deliverable->project->approver_id === (int) $user?->id);
            $isBrandManager = ($role === 'brand manager')
                || ($deliverable->project && (int) $deliverable->project->brand_manager_id === (int) $user?->id);
            $isCoordinator = in_array($role, ['coordinator', 'approver coordinator'])
                || ((int) $deliverable->coordinator_id === (int) $user?->id)
                || ($deliverable->project && (int) $deliverable->project->coordinator_id === (int) $user?->id);
            $canReassignCampaign = $user && (
                $user->isAdmin()
                || in_array($role, ['admin', 'owner', 'operations manager', 'brand manager', 'coordinator', 'approver coordinator'])
                || $isBrandManager
                || $isApprover
                || $isCoordinator
            );

            if (!$canReassignCampaign) {
                abort(403, 'Unauthorized. Reassigning deliverables can only be done by an Approver, Brand Manager, Coordinator, or Administrator.');
            }
        } else {
            // Retainer workflow authorization
            $isCreator = $user && ((int) $user->id === (int) $deliverable->effective_creator_id);
            $isProjectCreator = $deliverable->project && ((int) $user->id === (int) $deliverable->project->creator_id);
            if (!$user || (!$user->canReassign() && !$isCreator && !$isProjectCreator)) {
                abort(403, 'Unauthorized. Only coordinators and managerial roles can reassign deliverable team members.');
            }
        }

        $validated = $request->validate([
            'writer_id' => 'required|exists:users,id',
            'deadline' => 'nullable|date',
            'designer_deadline' => 'nullable|date',
            'reason' => 'nullable|string|max:500',
            'reassign_subtasks' => 'nullable|boolean',
        ]);

        $oldWriterId = $deliverable->writer_id;
        $newWriterId = $validated['writer_id'];
        $newWriter = User::find($newWriterId);

        $isOutlineAssignDesigner = $isCampaignOrPitch && $deliverable->isOutline() && (
            $deliverable->approval_stage === 'Coordinator' || 
            strtolower($newWriter?->role ?? '') === 'designer' ||
            empty($deliverable->designer_id)
        );

        if ($isOutlineAssignDesigner) {
            $fromUserId = $deliverable->designer_id ?: $deliverable->coordinator_id;
            $reassignmentRole = 'designer';
            $updatePayload = [
                'designer_id'    => $newWriterId,
                'assignee_name'  => $newWriter?->name ?? 'Unassigned',
                'approval_stage' => 'Designer',
            ];
            if (array_key_exists('designer_deadline', $validated) && !empty($validated['designer_deadline'])) {
                $updatePayload['designer_deadline'] = $validated['designer_deadline'];
            }
        } else {
            if ($oldWriterId == $newWriterId) {
                return response()->json(['success' => false, 'message' => 'Same writer selected.'], 422);
            }
            $fromUserId = $oldWriterId;
            $reassignmentRole = 'writer';
            $updatePayload = [
                'writer_id'     => $newWriterId,
                'assignee_name' => $newWriter?->name ?? 'Unassigned',
            ];
        }

        // Log the reassignment
        $reassignment = DeliverableReassignment::create([
            'deliverable_id' => $deliverable->id,
            'role' => $reassignmentRole,
            'from_user_id' => $fromUserId,
            'to_user_id' => $newWriterId,
            'reassigned_by_user_id' => $user->id,
            'reason' => $validated['reason'] ?? null,
        ]);

        // Update the deliverable
        if (array_key_exists('deadline', $validated) && !empty($validated['deadline'])) {
            $updatePayload['deadline'] = $validated['deadline'];
        }
        $deliverable->update($updatePayload);

        // Batch subtasks if requested
        if ($request->boolean('reassign_subtasks') && $deliverable->subtasks()->count() > 0) {
            foreach ($deliverable->subtasks as $subtask) {
                $subFromId = $isOutlineAssignDesigner ? ($subtask->designer_id ?: $subtask->coordinator_id) : $subtask->writer_id;
                if ($subFromId != $newWriterId) {
                    DeliverableReassignment::create([
                        'deliverable_id' => $subtask->id,
                        'role' => $reassignmentRole,
                        'from_user_id' => $subFromId,
                        'to_user_id' => $newWriterId,
                        'reassigned_by_user_id' => $user->id,
                        'reason' => ($validated['reason'] ?? '') ? ($validated['reason'] . ' (Subtask)') : 'Batch subtask reassignment',
                    ]);
                    $subtaskUpdate = [
                        $isOutlineAssignDesigner ? 'designer_id' : 'writer_id' => $newWriterId,
                        'assignee_name' => $newWriter?->name ?? 'Unassigned',
                    ];
                    if ($isOutlineAssignDesigner) {
                        $subtaskUpdate['approval_stage'] = 'Designer';
                        if (!empty($validated['designer_deadline'])) {
                            $subtaskUpdate['designer_deadline'] = $validated['designer_deadline'];
                        }
                    }
                    if (!empty($validated['deadline'])) {
                        $subtaskUpdate['deadline'] = $validated['deadline'];
                    }
                    $subtask->update($subtaskUpdate);
                }
            }
        }

        // Notify the new writer / designer
        if ($newWriter) {
            try {
                $roleNotifyTitle = $isOutlineAssignDesigner ? 'Designer' : 'Writer/Assignee';
                $newWriter->notify(new DeliverableUpdated(
                    $deliverable,
                    "reassigned the deliverable to you ({$roleNotifyTitle})",
                    'reassignment',
                    $user
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to send DeliverableUpdated notification: ' . $e->getMessage());
            }
        }

        // Dispatch real-time board update
        try {
            \App\Events\DeliverablesUpdated::dispatch($deliverable->project_id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliverablesUpdated broadcast error: ' . $e->getMessage());
        }

        $fromName = $fromUserId ? User::find($fromUserId)?->name : 'Unassigned';
        $toName = $newWriter?->name ?? 'Unknown';

        return response()->json([
            'success' => true,
            'message' => $isOutlineAssignDesigner 
                ? "Assigned designer {$toName}." 
                : "Reassigned deliverable from {$fromName} to {$toName}.",
            'writer_name' => $toName,
            'assignee_name' => $toName,
            'writer_id' => $newWriterId,
            'designer_id' => $isOutlineAssignDesigner ? $newWriterId : $deliverable->designer_id,
            'designer_deadline' => $deliverable->designer_deadline ? $deliverable->designer_deadline->format('Y-m-d') : null,
            'designer_deadline_formatted' => $deliverable->designer_deadline ? $deliverable->designer_deadline->format('M d, Y') : null,
            'approval_stage' => $deliverable->approval_stage,
            'status' => $deliverable->status,
            'reassignment' => [
                'id' => $reassignment->id,
                'role' => $reassignment->role,
                'from_user_name' => $fromName,
                'to_user_name' => $toName,
                'reassigned_by_name' => $user->name,
                'reason' => $reassignment->reason,
                'date' => now()->format('d M, Y h:i A'),
                'created_at' => now()->toISOString(),
            ],
        ]);
    }

    public function updateDesignerDeadline(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        if (!$user->isAdmin() && !in_array($user->role, ['Brand Manager', 'Coordinator', 'Approver Coordinator', 'Operations Manager'])) {
            abort(403, 'Unauthorized to update designer deadline.');
        }

        $validated = $request->validate([
            'designer_deadline' => 'nullable|date',
        ]);

        $updateData = [
            'designer_deadline' => $validated['designer_deadline'] ?: null,
        ];
        if ($deliverable->isDirectDesign()) {
            $updateData['deadline'] = $validated['designer_deadline'] ?: null;
        }
        $deliverable->update($updateData);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Designer deadline updated successfully.',
                'designer_deadline' => $deliverable->designer_deadline ? $deliverable->designer_deadline->format('Y-m-d') : null,
                'designer_deadline_formatted' => $deliverable->designer_deadline ? $deliverable->designer_deadline->format('d M Y') : '—',
            ]);
        }

        return redirect()->back()->with('success', 'Designer deadline updated successfully.');
    }

    public function updateRevisionDeadline(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();
        $userRole = strtolower(str_replace([' ', '_'], '', $user->role ?? ''));
        $allowedRoles = ['brandmanager', 'coordinator', 'approvercoordinator', 'operationsmanager', 'writer', 'approver', 'owner', 'admin'];
        if (!$user->isAdmin() && !in_array($userRole, $allowedRoles)) {
            abort(403, 'Unauthorized to update revision deadline.');
        }

        $validated = $request->validate([
            'revision_deadline' => 'nullable|date',
        ]);

        $deliverable->update([
            'revision_deadline' => $validated['revision_deadline'] ?: null,
        ]);

        // Also update the latest revision entry if one exists
        $latestRev = $deliverable->revisionsHistory()->latest()->first();
        if ($latestRev) {
            $latestRev->update([
                'revision_deadline' => $validated['revision_deadline'] ?: null,
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Revision deadline updated successfully.',
                'revision_deadline' => $deliverable->revision_deadline ? $deliverable->revision_deadline->format('Y-m-d') : null,
                'revision_deadline_formatted' => $deliverable->revision_deadline ? $deliverable->revision_deadline->format('d M Y') : '—',
            ]);
        }

        return redirect()->back()->with('success', 'Revision deadline updated successfully.');
    }

    public function updateChecklist(Request $request, Deliverable $deliverable)
    {
        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Checklist updated successfully.']);
        }
        return redirect()->back()->with('success', 'Checklist updated successfully.');
    }

    /**
     * Generate a presigned URL for direct S3 upload.
     */
    public function generatePresignedUrl(Request $request)
    {
        $request->validate([
            'filename' => 'required|string|max:255',
            'folder' => 'required|string|in:artwork,references,briefs,brand_logos,revision_images'
        ]);

        $extension = strtolower(pathinfo($request->filename, PATHINFO_EXTENSION));
        $allowedExtensions = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg', 'mp4', 'mov', 'avi', 'webm', 'pdf', 'doc', 'docx', 'ppt', 'pptx', 'txt', 'zip', 'ai', 'psd', 'eps'];
        if (!in_array($extension, $allowedExtensions)) {
            return response()->json(['error' => 'File extension not permitted.'], 422);
        }

        $originalName = pathinfo($request->filename, PATHINFO_FILENAME);
        $safeName = \Illuminate\Support\Str::slug($originalName);
        $safeName = !empty($safeName) ? substr($safeName, 0, 50) : 'file';
        $filename = date('Y-m-d') . '_' . $safeName . '_' . \Illuminate\Support\Str::random(10) . '.' . $extension;
        
        $path = $request->folder . '/' . $filename;
        
        try {
            $client = \Illuminate\Support\Facades\Storage::disk('s3')->getClient();
            $command = $client->getCommand('PutObject', [
                'Bucket' => config('filesystems.disks.s3.bucket'),
                'Key'    => $path,
                'ContentType' => $request->content_type ?? 'application/octet-stream',
            ]);
            $presignedRequest = $client->createPresignedRequest($command, '+60 minutes');
            $url = (string) $presignedRequest->getUri();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('S3 presigning unavailable, using local endpoint fallback: ' . $e->getMessage());
            $url = asset('storage/' . $path);
        }
        
        return response()->json([
            'url' => $url,
            'path' => $path,
            'full_url' => \Illuminate\Support\Facades\Storage::disk('s3')->url($path)
        ]);
    }

    /**
     * Advance the deliverable to the next workflow stage.
     */
    public function submitStage(Request $request, Deliverable $deliverable)
    {
        if ($request->has('delete_final_designs') || $request->has('delete_final_designs_file_indices') || $request->has('delete_final_designs_file_index') || $request->has('target_artwork_files')) {
            $user = auth()->user();
            if (!$deliverable->canUserRemoveArtwork($user)) {
                abort(403, 'Unauthorized action: only the person who uploaded this artwork can remove it.');
            }
            
            $existingArt = $deliverable->getFinalDesignsArray();
            $targetUrl = $request->input('target_artwork_file') ?: $request->input('file_url') ?: $request->input('url');
            if (!$targetUrl && is_string($request->input('delete_final_designs')) && strlen($request->input('delete_final_designs')) > 1) {
                $targetUrl = $request->input('delete_final_designs');
            }
            $targetFiles = array_filter(array_merge((array)$request->input('target_artwork_files'), $targetUrl ? [$targetUrl] : []));
            
            if (!empty($existingArt)) {
                if ($request->has('delete_final_designs_file_indices') || $request->has('delete_final_designs_file_index')) {
                    $indices = (array) $request->input('delete_final_designs_file_indices', [$request->input('delete_final_designs_file_index')]);
                    foreach ($indices as $idx) {
                        $idx = (int)$idx;
                        if (isset($existingArt[$idx])) {
                            $this->deletePhysicalFile($existingArt[$idx]);
                            unset($existingArt[$idx]);
                        }
                    }
                    $existingArt = array_values($existingArt);
                    $deliverable->final_designs = empty($existingArt) ? null : (count($existingArt) === 1 ? $existingArt[0] : json_encode($existingArt));
                } elseif (!empty($targetFiles) && count($existingArt) > 1) {
                    foreach ($targetFiles as $tFile) {
                        $cleanedTarget = preg_replace('/\?.*$/', '', $tFile);
                        $targetPath = parse_url($cleanedTarget, PHP_URL_PATH) ?? $cleanedTarget;
                        $targetFilename = basename($targetPath);
                        foreach ($existingArt as $k => $f) {
                            $cleanedF = preg_replace('/\?.*$/', '', $f);
                            $fPath = parse_url($cleanedF, PHP_URL_PATH) ?? $cleanedF;
                            $fFilename = basename($fPath);
                            if ($f === $tFile 
                                || $cleanedF === $cleanedTarget 
                                || rawurldecode($fFilename) === rawurldecode($targetFilename)
                                || basename($f) === basename($tFile)
                                || str_ends_with(rawurldecode($cleanedTarget), rawurldecode($cleanedF))
                                || str_ends_with(rawurldecode($cleanedF), rawurldecode($cleanedTarget))
                            ) {
                                $this->deletePhysicalFile($f);
                                unset($existingArt[$k]);
                                break;
                            }
                        }
                    }
                    $existingArt = array_values($existingArt);
                    $deliverable->final_designs = empty($existingArt) ? null : (count($existingArt) === 1 ? $existingArt[0] : json_encode($existingArt));
                } else {
                    foreach ($existingArt as $f) {
                        $this->deletePhysicalFile($f);
                    }
                    $deliverable->final_designs = null;
                }

                if (empty($deliverable->final_designs) && empty($deliverable->final_designs_link)) {
                    $deliverable->artwork_uploaded_by = null;
                }
                $deliverable->save();
            }

            $request->request->remove('delete_final_designs_file_indices');
            $request->request->remove('delete_final_designs_file_index');
            $request->request->remove('target_artwork_files');
            $request->request->remove('target_artwork_file');
            $request->request->remove('delete_final_designs');
            
            if (!$request->filled('action')) {
                return $request->wantsJson()
                    ? response()->json(['success' => true, 'message' => 'Artwork file removed.', 'deliverable' => $deliverable->fresh()])
                    : redirect()->back()->with('success', 'Artwork file removed successfully.');
            }
        }

        if ($request->has('delete_final_designs_link') || $request->has('delete_final_designs_url_indices') || $request->filled('target_artwork_url')) {
            $user = auth()->user();
            if (!$deliverable->canUserRemoveArtwork($user)) {
                abort(403, 'Unauthorized action: only the person who uploaded this artwork can remove it.');
            }
            if ($request->has('delete_final_designs_url_indices') || $request->filled('target_artwork_url')) {
                $existingArtUrls = $deliverable->getFinalDesignsUrlsArray();
                if ($request->has('delete_final_designs_url_indices')) {
                    $delArtUrlIndices = (array)$request->input('delete_final_designs_url_indices');
                    foreach ($delArtUrlIndices as $idx) {
                        unset($existingArtUrls[(int)$idx]);
                    }
                }
                if ($request->filled('target_artwork_url')) {
                    $targetUrl = trim($request->input('target_artwork_url'));
                    foreach ($existingArtUrls as $k => $u) {
                        if (trim($u) === $targetUrl) {
                            unset($existingArtUrls[$k]);
                            break;
                        }
                    }
                }
                $artUrlsList = array_values($existingArtUrls);
                $deliverable->final_designs_link = empty($artUrlsList) ? null : (count($artUrlsList) === 1 ? $artUrlsList[0] : json_encode($artUrlsList));
                $request->request->remove('delete_final_designs_url_indices');
                $request->request->remove('target_artwork_url');
                $request->request->remove('delete_final_designs_link');
            } else {
                $deliverable->final_designs_link = null;
                $request->request->remove('delete_final_designs_link');
            }
            if (empty($deliverable->final_designs) && empty($deliverable->final_designs_link)) {
                $deliverable->artwork_uploaded_by = null;
            }
            $deliverable->save();
            
            if (!$request->filled('action')) {
                return $request->wantsJson()
                    ? response()->json(['success' => true, 'message' => 'Artwork link removed.'])
                    : redirect()->back()->with('success', 'Artwork link removed successfully.');
            }
        }

        if ($request->input('action') === 'save_only') {
            $user = auth()->user();
            $userRole = strtolower(str_replace(' ', '', $user->role));

            if ($deliverable->isOtherDeliverable()) {
                $isAssignStage = in_array($deliverable->approval_stage, ['Assign', 'Assignee', 'Writer']) || !$deliverable->approval_stage;
                $isAssignedPerson = ($deliverable->writer_id && $user->id == $deliverable->writer_id) ||
                                    ($deliverable->designer_id && $user->id == $deliverable->designer_id) ||
                                    ($deliverable->coordinator_id && $user->id == $deliverable->coordinator_id) ||
                                    ($deliverable->assignee_name && $deliverable->assignee_name === $user->name);

                if ($isAssignStage) {
                    $isAssigned = $user->isAdmin() || $isAssignedPerson;
                } else {
                    $isAssigned = $user->isAdmin() ||
                                  $isAssignedPerson ||
                                  ($deliverable->brand_manager_id && $user->id == $deliverable->brand_manager_id) ||
                                  ($deliverable->project && $user->id == $deliverable->project->brand_manager_id) ||
                                  $deliverable->canUserRemoveReference($user) ||
                                  in_array($user->role, ['Brand Manager', 'Operations Manager']);
                }
                if (!$isAssigned) {
                    abort(403, 'Other deliverables can only be edited by the assigned person.');
                }
                $canEditContent = true;
            } else {
                $isWriterStage = in_array($deliverable->approval_stage, ['Writer', 'Assignee', 'Writer Review', 'Assign']);
                $hasWriterRole = in_array($userRole, ['writer', 'assignee']);
                $isAssignedWriter = ($deliverable->writer_id && $user->id == $deliverable->writer_id);
                $isUnassignedWriter = (!$deliverable->writer_id && $hasWriterRole);
                $isBrandManagerOrAdmin = $user->isAdmin() || in_array($userRole, ['brandmanager', 'operationsmanager']);
                
                $canEditContent = $isBrandManagerOrAdmin || ($isWriterStage && ($isAssignedWriter || $isUnassignedWriter));
            }

            $canEditBriefAndRef = !$deliverable->isOtherDeliverable() || ($isAssignedPerson ?? false) || $user->isAdmin() || $deliverable->canUserRemoveReference($user);

            $isCampaignOrPitch = in_array($deliverable->project?->workflow_type ?? '', ['campaign', 'pitch']);
            if ($isCampaignOrPitch) {
                $assignedUserId = $deliverable->writer_id ?: ($deliverable->designer_id ?: ($deliverable->coordinator_id ?: null));
                $hasAssignee = !empty($assignedUserId);
                $isAdmin = $user && ($user->isAdmin() || in_array($user->role, ['Admin', 'Owner', 'Operations Manager']));
                $isAssignedPerson = ($assignedUserId && (int)$user->id === (int)$assignedUserId) ||
                                    ($deliverable->assignee_name && $deliverable->assignee_name === $user->name);

                if ($hasAssignee) {
                    $canEditBrief = $isAdmin || $isAssignedPerson;
                    $canEditContent = $isAdmin || $isAssignedPerson;
                } else {
                    $canEditBrief = $isAdmin ||
                        in_array($user->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager', 'Approver', 'Approver Coordinator']) ||
                        $deliverable->project?->lead_id == $user->id ||
                        $deliverable->project?->brand_manager_id == $user->id ||
                        $deliverable->project?->approver_id == $user->id ||
                        $deliverable->brand_manager_id == $user->id ||
                        $deliverable->approver_id == $user->id;
                }
            } else {
                $canEditBrief = $canEditBriefAndRef;
            }

            if ($canEditContent) {
                if ($request->has('title') && (!$isCampaignOrPitch || $canEditBrief)) $deliverable->title = $request->title;
                if ($canEditBrief) {
                    if ($request->has('concept')) {
                        $deliverable->concept = $request->concept;
                        if ($deliverable->isDirectDesign()) {
                            $deliverable->notes = $request->concept;
                        }
                    }
                    if ($request->has('notes')) {
                        $deliverable->notes = $request->notes;
                        if ($deliverable->isDirectDesign()) {
                            $deliverable->concept = $request->notes;
                        }
                    }
                }
                if ($request->has('caption')) $deliverable->caption = $request->caption;
                if ($request->has('post_copy')) $deliverable->post_copy = $request->post_copy;
                if ($request->has('final_designs_link')) $deliverable->final_designs_link = $request->final_designs_link;
                
                if ($canEditBriefAndRef) {
                    // Handle deletion of specific reference URLs
                    if ($request->has('delete_reference_url_indices')) {
                        if (!$deliverable->canUserRemoveReference()) {
                            abort(403, 'Unauthorized action: only the person who uploaded this reference can remove it.');
                        }
                        $delUrlIndices = (array)$request->input('delete_reference_url_indices');
                        $existingUrls = $deliverable->getReferenceUrlsArray();
                        foreach ($delUrlIndices as $idx) {
                            unset($existingUrls[(int)$idx]);
                        }
                        $urlsList = array_values($existingUrls);
                        $deliverable->reference = empty($urlsList) ? null : (count($urlsList) === 1 ? $urlsList[0] : json_encode($urlsList));
                        if (empty($deliverable->reference) && empty($deliverable->reference_file)) {
                            $deliverable->reference_uploaded_by = null;
                        }
                    } else {
                        // Combine reference URLs from single input or reference_urls[] array
                        $urlsList = [];
                        $rawUrls = array_merge(
                            $request->has('reference') ? (array)$request->input('reference') : [],
                            $request->has('reference_urls') ? (array)$request->input('reference_urls') : []
                        );
                        foreach ($rawUrls as $item) {
                            if (empty($item)) continue;
                            if (is_array($item)) {
                                $urlsList = array_merge($urlsList, $item);
                            } elseif (is_string($item)) {
                                $trimmed = trim($item);
                                if (str_starts_with($trimmed, '[')) {
                                    $jsonParsed = json_decode($trimmed, true);
                                    if (is_array($jsonParsed)) {
                                        $urlsList = array_merge($urlsList, $jsonParsed);
                                        continue;
                                    }
                                }
                                $parsed = preg_split('/[\r\n,]+/', $trimmed);
                                $urlsList = array_merge($urlsList, $parsed);
                            }
                        }
                        $urlsList = array_values(array_unique(array_filter(array_map('trim', $urlsList))));
                        if (!empty($urlsList)) {
                            $newRef = count($urlsList) === 1 ? $urlsList[0] : json_encode($urlsList);
                            if ($newRef !== $deliverable->reference) {
                                $deliverable->reference = $newRef;
                                $deliverable->reference_uploaded_by = auth()->id();
                            }
                        } elseif ($request->has('reference') || $request->has('reference_urls')) {
                            if ($deliverable->reference !== null) {
                                if (!$deliverable->canUserRemoveReference()) {
                                    abort(403, 'Unauthorized action: only the person who uploaded this reference can remove it.');
                                }
                                $deliverable->reference = null;
                                if (empty($deliverable->reference_file)) {
                                    $deliverable->reference_uploaded_by = null;
                                }
                            }
                        }
                    }
                }
            }
            if ($request->has('work_hours')) {
                $newWorkHours = $request->work_hours ?: null;
                $oldWorkHours = $deliverable->work_hours;
                
                if ($newWorkHours != $oldWorkHours) {
                    $isDesigner = $userRole === 'designer';
                    $isAssignedDesigner = ($deliverable->designer_id && $user->id == $deliverable->designer_id);
                    $isUnassignedDesigner = (!$deliverable->designer_id && $isDesigner);
                    if (!$user->isAdmin() && !($isDesigner && ($isAssignedDesigner || $isUnassignedDesigner))) {
                        abort(403, 'Unauthorized action: only the designer can edit work hours.');
                    }
                    $deliverable->work_hours = $newWorkHours;
                }
            }
            if ($request->has('deadline')) {
                $newDeadline = $request->deadline ?: null;
                $oldDeadline = $deliverable->deadline ? \Carbon\Carbon::parse($deliverable->deadline)->format('Y-m-d') : null;
                
                if ($newDeadline !== $oldDeadline) {
                    $isBrandManagerOrAdmin = $user->isAdmin() || in_array($userRole, ['brandmanager', 'operationsmanager']);
                    if (!$isBrandManagerOrAdmin) {
                        abort(403, 'Unauthorized action: only Brand Managers or Admins can edit the deadline.');
                    }
                    $deliverable->deadline = $newDeadline;
                    if ($deliverable->isDirectDesign()) {
                        $deliverable->designer_deadline = $newDeadline;
                    }
                }
            }
            if ($request->has('designer_deadline')) {
                $newDesDeadline = $request->designer_deadline ?: null;
                $deliverable->designer_deadline = $newDesDeadline;
                if ($deliverable->isDirectDesign()) {
                    $deliverable->deadline = $newDesDeadline;
                }
            }
            if ($request->has('revision_deadline')) {
                $deliverable->revision_deadline = $request->revision_deadline ?: null;
            }
            
            if ($canEditBriefAndRef) {
                if ($request->boolean('delete_reference_file')) {
                    if (!$deliverable->canUserRemoveReference()) {
                        abort(403, 'Unauthorized action: only the person who uploaded this reference can remove it.');
                    }
                    foreach ($deliverable->getReferenceFilesArray() as $path) {
                        $this->deletePhysicalFile($path);
                    }
                    $deliverable->reference_file = null;
                    if (empty($deliverable->reference)) {
                        $deliverable->reference_uploaded_by = null;
                    }
                }

                if ($request->has('delete_reference_file_indices') || $request->has('delete_reference_file_index')) {
                    if (!$deliverable->canUserRemoveReference()) {
                        abort(403, 'Unauthorized action: only the person who uploaded this reference can remove it.');
                    }
                    $indices = $request->input('delete_reference_file_indices', [$request->input('delete_reference_file_index')]);
                    $existing = $deliverable->getReferenceFilesArray();
                    foreach ((array)$indices as $idx) {
                        $idx = (int)$idx;
                        if (isset($existing[$idx])) {
                            $this->deletePhysicalFile($existing[$idx]);
                            unset($existing[$idx]);
                        }
                    }
                    $existing = array_values($existing);
                    $deliverable->reference_file = empty($existing) ? null : (count($existing) === 1 ? $existing[0] : json_encode($existing));
                    if (empty($deliverable->reference_file) && empty($deliverable->reference)) {
                        $deliverable->reference_uploaded_by = null;
                    }
                }

                $newRefFiles = [];
                $filesToCheck = [];
                if ($request->hasFile('reference_files')) {
                    $files = $request->file('reference_files');
                    $filesToCheck = is_array($files) ? $files : [$files];
                } elseif ($request->hasFile('reference_file')) {
                    $files = $request->file('reference_file');
                    $filesToCheck = is_array($files) ? $files : [$files];
                }

                foreach ($filesToCheck as $f) {
                    if ($f && $f->isValid()) {
                        $newRefFiles[] = $this->moveUploadedFile($f, 'references');
                    }
                }

                if (!empty($newRefFiles)) {
                    $existing = $request->boolean('delete_reference_file') ? [] : $deliverable->getReferenceFilesArray();
                    $merged = array_merge($existing, $newRefFiles);
                    $deliverable->reference_file = count($merged) === 1 ? $merged[0] : json_encode($merged);
                    $deliverable->reference_uploaded_by = auth()->id();
                } elseif ($request->has('reference_file') && is_string($request->reference_file) && !empty($request->reference_file)) {
                    $deliverable->reference_file = \Illuminate\Support\Facades\Storage::disk('s3')->url(ltrim($request->reference_file, '/'));
                    $deliverable->reference_uploaded_by = auth()->id();
                }
            }
            
            // Enforce: Designers can only upload or modify artwork during the 'Designer' stage
            $hasArtworkUpload = $request->has('final_designs_link') ||
                                $request->has('final_designs_urls') ||
                                $request->hasFile('final_designs_files') ||
                                $request->hasFile('final_designs_file') ||
                                ($request->has('final_designs_file') && is_string($request->final_designs_file) && !empty($request->final_designs_file));
            $isDesignerUser = ($user->role === 'Designer') || ($deliverable->designer_id && (int)$user->id === (int)$deliverable->designer_id);
            if ($deliverable->workflow_type === 'retainer' && $hasArtworkUpload && $isDesignerUser && !$user->isAdmin() && !in_array($user->role, ['Brand Manager', 'Operations Manager'])) {
                if ($deliverable->approval_stage !== 'Designer') {
                    abort(403, 'Designers can only upload artwork during the In Design stage.');
                }
            }

            // Artwork URLs combining & index removal
            if ($request->has('delete_final_designs_url_indices')) {
                if (!$deliverable->canUserRemoveArtwork()) {
                    abort(403, 'Unauthorized action: only the person who uploaded this artwork can remove it.');
                }
                $delArtUrlIndices = (array)$request->input('delete_final_designs_url_indices');
                $existingArtUrls = $deliverable->getFinalDesignsUrlsArray();
                foreach ($delArtUrlIndices as $idx) {
                    unset($existingArtUrls[(int)$idx]);
                }
                $artUrlsList = array_values($existingArtUrls);
                $deliverable->final_designs_link = empty($artUrlsList) ? null : (count($artUrlsList) === 1 ? $artUrlsList[0] : json_encode($artUrlsList));
                if (empty($deliverable->final_designs_link) && empty($deliverable->final_designs)) {
                    $deliverable->artwork_uploaded_by = null;
                }
            } elseif ($request->has('final_designs_link') || $request->has('final_designs_urls')) {
                $artUrlsList = [];
                $rawArtUrls = array_merge(
                    $request->has('final_designs_link') ? (array)$request->input('final_designs_link') : [],
                    $request->has('final_designs_urls') ? (array)$request->input('final_designs_urls') : []
                );
                foreach ($rawArtUrls as $item) {
                    if (empty($item)) continue;
                    if (is_array($item)) {
                        $artUrlsList = array_merge($artUrlsList, $item);
                    } elseif (is_string($item)) {
                        $trimmed = trim($item);
                        if (str_starts_with($trimmed, '[')) {
                            $jsonParsed = json_decode($trimmed, true);
                            if (is_array($jsonParsed)) {
                                $artUrlsList = array_merge($artUrlsList, $jsonParsed);
                                continue;
                            }
                        }
                        $parsed = preg_split('/[\r\n,]+/', $trimmed);
                        $artUrlsList = array_merge($artUrlsList, $parsed);
                    }
                }
                $artUrlsList = array_values(array_unique(array_filter(array_map('trim', $artUrlsList))));
                $newArtLink = empty($artUrlsList) ? null : (count($artUrlsList) === 1 ? $artUrlsList[0] : json_encode($artUrlsList));
                if ($newArtLink !== $deliverable->final_designs_link) {
                    if ($newArtLink === null && $deliverable->final_designs_link !== null) {
                        if (!$deliverable->canUserRemoveArtwork()) {
                            abort(403, 'Unauthorized action: only the person who uploaded this artwork can remove it.');
                        }
                    }
                    $deliverable->final_designs_link = $newArtLink;
                    if (!empty($artUrlsList)) {
                        $deliverable->artwork_uploaded_by = auth()->id();
                    } elseif (empty($deliverable->final_designs)) {
                        $deliverable->artwork_uploaded_by = null;
                    }
                }
            }

            // Handle artwork file index deletion
            if ($request->has('delete_final_designs_file_indices') || $request->has('delete_final_designs_file_index')) {
                if (!$deliverable->canUserRemoveArtwork()) {
                    abort(403, 'Unauthorized action: only the person who uploaded this artwork can remove it.');
                }
                $artIndices = $request->input('delete_final_designs_file_indices', [$request->input('delete_final_designs_file_index')]);
                $existingArt = $deliverable->getFinalDesignsArray();
                foreach ((array)$artIndices as $idx) {
                    $idx = (int)$idx;
                    if (isset($existingArt[$idx])) {
                        $this->deletePhysicalFile($existingArt[$idx]);
                        unset($existingArt[$idx]);
                    }
                }
                $existingArt = array_values($existingArt);
                $deliverable->final_designs = empty($existingArt) ? null : (count($existingArt) === 1 ? $existingArt[0] : json_encode($existingArt));
                if (empty($deliverable->final_designs) && empty($deliverable->final_designs_link)) {
                    $deliverable->artwork_uploaded_by = null;
                }
            }

            // Handle multi artwork file uploads
            $newArtFiles = [];
            $artFilesToCheck = [];
            if ($request->hasFile('final_designs_files')) {
                $files = $request->file('final_designs_files');
                $artFilesToCheck = is_array($files) ? $files : [$files];
            } elseif ($request->hasFile('final_designs_file')) {
                $files = $request->file('final_designs_file');
                $artFilesToCheck = is_array($files) ? $files : [$files];
            }

            foreach ($artFilesToCheck as $f) {
                if ($f && $f->isValid()) {
                    $newArtFiles[] = $this->moveUploadedFile($f, 'artwork');
                }
            }

            if (!empty($newArtFiles)) {
                $existingArt = $request->boolean('delete_final_designs') ? [] : $deliverable->getFinalDesignsArray();
                $mergedArt = array_merge($existingArt, $newArtFiles);
                $deliverable->final_designs = count($mergedArt) === 1 ? $mergedArt[0] : json_encode($mergedArt);
                $deliverable->artwork_uploaded_by = auth()->id();
            } elseif ($request->has('final_designs_file') && is_string($request->final_designs_file) && !empty($request->final_designs_file)) {
                $deliverable->final_designs = \Illuminate\Support\Facades\Storage::disk('s3')->url(ltrim($request->final_designs_file, '/'));
                $deliverable->artwork_uploaded_by = auth()->id();
            }
            
            $deliverable->save();
            
            if ($request->wantsJson() || $request->ajax()) {
                $deliverable->load(['writer', 'designer', 'brandManager', 'approver', 'coordinator', 'furtherApprover', 'project.brand']);
                $deliverable->append(['subtask_type', 'subtask_copy', 'subtask_type_colors', 'associates', 'revisions_history', 'approvals_history', 'reassignments_history', 'workflow_stages', 'is_other_deliverable', 'is_direct_design']);
                return response()->json([
                    'success' => true,
                    'message' => 'Deliverable content saved successfully.',
                    'deliverable' => $deliverable
                ]);
            }

            return redirect()->back()->with('success', 'Deliverable content saved successfully.');
        }

        $result = $this->internallyAdvanceStage($deliverable, array_merge($request->all(), $request->allFiles()));

        if (!$result['success']) {
            return $request->wantsJson() 
                ? response()->json(['success' => false, 'message' => $result['message']], $result['code'] ?? 422)
                : redirect()->back()->with('error', $result['message']);
        }

        // If this is a subtask, automatically sync parent stage if all subtasks have advanced
        if ($deliverable->parent_deliverable_id) {
            $parent = $deliverable->parent;
            if ($parent) {
                $siblingSubtasks = $parent->subtasks()->get();
                $stages = $deliverable->getStages();
                $minStageIdx = null;

                foreach ($siblingSubtasks as $sub) {
                    $idx = array_search($sub->approval_stage, $stages);
                    if ($idx === false) continue;
                    if ($minStageIdx === null || $idx < $minStageIdx) {
                        $minStageIdx = $idx;
                    }
                }

                if ($minStageIdx !== null) {
                    $parentIdx = array_search($parent->approval_stage, $stages);
                    if ($parentIdx !== false && $minStageIdx > $parentIdx) {
                        $parent->approval_stage = $stages[$minStageIdx];
                        $parent->progress_percent = $parent->getStageProgress();
                        $parent->status = ($parent->approval_stage === 'Closed') ? 'Done' : 'To Do';
                        $parent->save();
                    }
                }
            }
        }

        return $request->wantsJson() 
            ? response()->json(['success' => true, 'message' => $result['message']])
            : redirect()->back()->with('success', $result['message']);
    }

    /**
     * Advance the entire batch (parent + all subtasks) to the next workflow stage.
     */
    public function batchSubmit(Request $request, Deliverable $deliverable)
    {
        // Support both JSON (application/json) and FormData (multipart/form-data) submissions
        $rawBatchData = $request->input('batch_data', null);
        $batchData = is_string($rawBatchData) ? (json_decode($rawBatchData, true) ?? []) : ($rawBatchData ?: []);
        
        // Ensure we have current subtasks
        $deliverable->load('subtasks');
        $subtasks = $deliverable->subtasks;

        // Enforce: all subtasks must be at the same stage as the parent before batch submit is allowed
        $parentStage = $deliverable->approval_stage;
        $stages = $deliverable->getStages();
        $currIdx = array_search($parentStage, $stages);

        $parentStageNorm = $parentStage ?: $stages[0];
        foreach ($subtasks as $subtask) {
            $subStage = $subtask->approval_stage ?: $stages[0];
            if ($subStage !== $parentStageNorm) {
                return $request->wantsJson()
                    ? response()->json([
                        'success' => false,
                        'message' => 'All subtasks must be at the same stage before a batch action can be performed.'
                    ], 422)
                    : redirect()->back()->with('error', 'All subtasks must be at the same stage before a batch action can be performed.');
            }
        }

        $allTasks = collect([$deliverable])->concat($subtasks->all());
        
        $nextStage = $deliverable->getNextStage($request->all());
        
        if (!$nextStage) {
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Batch is already at the final stage.'], 400)
                : redirect()->back()->with('error', 'Batch is already at the final stage.');
        }

        // Shared Role Validation (check if parent's logic allows the transition)
        $dummy = clone $deliverable;
        $valResult = $this->internallyAdvanceStage($dummy, $request->all(), true); // Dry run
        if (!$valResult['success']) {
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $valResult['message']], $valResult['code'] ?? 422)
                : redirect()->back()->with('error', $valResult['message']);
        }

        try {
            \DB::beginTransaction();

            $parentStage = $deliverable->approval_stage;

            foreach ($allTasks as $task) {
                // Skip tasks that are not at the same stage as the parent (they have either moved ahead or are behind)
                if ($task->id !== $deliverable->id && $task->approval_stage !== $parentStage) {
                    continue;
                }

                // Ensure task belongs to the same project context if needed
                $taskSpecificData = $batchData[$task->id] ?? [];
                $mergedData = array_merge($request->all(), $taskSpecificData);

                // Handle per-task reference image uploads (FormData submissions)
                if ($request->hasFile("reference_files.{$task->id}")) {
                    $mergedData['reference_file'] = $this->moveUploadedFile(
                        $request->file("reference_files.{$task->id}"),
                        'references'
                    );
                }

                $result = $this->internallyAdvanceStage($task, $mergedData);
                if (!$result['success']) {
                    \DB::rollBack();
                    return $request->wantsJson()
                        ? response()->json(['success' => false, 'message' => "Task #{$task->id} failed: " . $result['message']], 422)
                        : redirect()->back()->with('error', "Task #{$task->id} failed: " . $result['message']);
                }
            }

            // Sync parent stage if a subtask was individually submitted
            if ($deliverable->parent_deliverable_id) {
                $parent = $deliverable->fresh()->parent;
                if ($parent) {
                    $siblingSubtasks = $parent->subtasks()->get();
                    $stageList = $deliverable->getStages();
                    $minStageIdx = null;

                    foreach ($siblingSubtasks as $sub) {
                        $idx = array_search($sub->approval_stage, $stageList);
                        if ($idx === false) continue;
                        if ($minStageIdx === null || $idx < $minStageIdx) {
                            $minStageIdx = $idx;
                        }
                    }

                    if ($minStageIdx !== null) {
                        $parentIdx = array_search($parent->approval_stage, $stageList);
                        if ($parentIdx !== false && $minStageIdx > $parentIdx) {
                            $parent->approval_stage = $stageList[$minStageIdx];
                            $parent->progress_percent = $parent->getStageProgress();
                            $parent->status = ($parent->approval_stage === 'Closed') ? 'Done' : 'To Do';
                            $parent->save();
                        }
                    }
                }
            }

            \DB::commit();
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => "Batch successfully submitted to {$nextStage} stage."])
                : redirect()->back()->with('success', "Batch successfully submitted to {$nextStage} stage.");

        } catch (\Exception $e) {
            \DB::rollBack();
            \Log::error("Batch Submit Error: " . $e->getMessage(), ['exception' => $e]);
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'An internal error occurred during batch processing: ' . $e->getMessage()], 500)
                : redirect()->back()->with('error', 'An internal error occurred during batch processing: ' . $e->getMessage());
        }
    }

    private function collectUploadedFiles($fileInput): array
    {
        if (empty($fileInput)) {
            return [];
        }
        $files = is_array($fileInput) ? $fileInput : [$fileInput];
        $flattened = [];
        array_walk_recursive($files, function($f) use (&$flattened) {
            if ($f instanceof \Illuminate\Http\UploadedFile && $f->isValid()) {
                $flattened[] = $f;
            }
        });
        return $flattened;
    }

    private function uploadReferenceFiles(array $uploadedFiles): array
    {
        $urls = [];
        foreach ($uploadedFiles as $file) {
            if ($file && $file->isValid()) {
                $urls[] = $this->moveUploadedFile($file, 'references');
            }
        }
        return $urls;
    }

    /**
     * Normalize one or more reference URLs into either a single URL string or a JSON-encoded array of URLs.
     */
    private function normalizeReferenceUrls(mixed $urlsInput, ?string $fallbackString = null): ?string
    {
        $urls = [];
        if (!empty($urlsInput)) {
            foreach ((array) $urlsInput as $u) {
                $u = trim((string) $u);
                if ($u !== '' && !in_array($u, $urls)) {
                    $urls[] = $u;
                }
            }
        }
        if (!empty($fallbackString)) {
            $split = preg_split('/[\r\n,]+/', (string) $fallbackString);
            foreach ($split as $u) {
                $u = trim($u);
                if ($u !== '' && !in_array($u, $urls)) {
                    $urls[] = $u;
                }
            }
        }
        if (empty($urls)) {
            return null;
        }
        return count($urls) === 1 ? $urls[0] : json_encode(array_values(array_unique($urls)));
    }

    private function moveUploadedFile($file, string $folder): string
    {
        if (!$file->isValid()) {
            throw new \Exception("File upload failed: " . $file->getErrorMessage());
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'bin');
        $dangerousExtensions = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'phps', 'cgi', 'pl', 'exe', 'sh', 'bash', 'bat', 'cmd', 'js', 'html', 'htm', 'pht'];
        if (in_array($extension, $dangerousExtensions)) {
            throw new \InvalidArgumentException("Uploaded file extension .{$extension} is not allowed.");
        }
        
        $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $safeName = \Illuminate\Support\Str::slug($originalName);
        $safeName = !empty($safeName) ? substr($safeName, 0, 50) : 'file';
        $filename = date('Y-m-d') . '_' . $safeName . '_' . \Illuminate\Support\Str::random(10) . '.' . $extension;
        
        try {
            $path = \Illuminate\Support\Facades\Storage::disk('s3')->putFileAs($folder, $file, $filename);
            if ($path !== false) {
                return \Illuminate\Support\Facades\Storage::disk('s3')->url($path);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("S3 upload failed for {$folder}/{$filename}, falling back to local public storage: " . $e->getMessage());
        }

        // Automatic local public disk fallback
        $localPath = $file->storeAs($folder, $filename, 'public');
        return asset('storage/' . $localPath);
    }

    /**
     * Centralized logic for advancing a deliverable stage.
     * Delegates to the isolated workflow driver (RetainerWorkflowService or CampaignWorkflowService).
     */
    private function internallyAdvanceStage(Deliverable $deliverable, array $data, $dryRun = false)
    {
        return $deliverable->getWorkflow()->advanceStage($deliverable, $data, auth()->user(), (bool)$dryRun);
    }

    /**
     * Move the deliverable back to the previous stage for revisions.
     */
    public function requestRevisions(Request $request, Deliverable $deliverable)
    {
        $stages = $deliverable->getStages();
        $firstStage = $stages[0]; 

        if ($deliverable->approval_stage !== $firstStage) {
            $validated = $request->validate([
                'revision_instructions' => 'required|string|max:1000',
                'revision_target'       => 'nullable|in:writer,designer',
                'revision_image'        => 'nullable', // allow string or file
                'revision_deadline'     => 'nullable|date',
            ]);

            // Handle optional image upload
            $imagePath = null;
            if ($request->has('revision_image') && is_string($request->revision_image)) {
                $imagePath = \Illuminate\Support\Facades\Storage::disk('s3')->url(ltrim($request->revision_image, '/'));
            } elseif ($request->hasFile('revision_image')) {
                $file = $request->file('revision_image');
                $imagePath = $this->moveUploadedFile($file, 'revision_images');
            }

            $result = $deliverable->getWorkflow()->requestRevisions($deliverable, $validated, $imagePath, auth()->user());

            if (!$result['success']) {
                return redirect()->back()->with('error', $result['message']);
            }

            return redirect()->back()->with('success', $result['message']);
        }
        return redirect()->back()->with('error', 'Cannot request revisions for this stage.');
    }

    /**
     * Batch request revisions for a deliverable and all its subtasks.
     */
    public function batchRevisions(Request $request, Deliverable $deliverable)
    {
        $validated = $request->validate([
            'revision_instructions' => 'required|string|max:2000',
            'revision_target'       => 'nullable|in:writer,designer',
            'revision_image'        => 'nullable|file|mimes:jpg,jpeg,png,gif,webp,mp4,mov,avi,webm,pdf|max:512000',
            'revision_deadline'     => 'nullable|date',
        ]);

        // Handle optional image upload once for the whole batch
        $imagePath = null;
        if ($request->hasFile('revision_image')) {
            $file = $request->file('revision_image');
            $imagePath = $this->moveUploadedFile($file, 'revision_images');
        }

        // Enforce: all subtasks must be at the same stage before batch revision
        $deliverable->load('subtasks');
        $batchStages = $deliverable->getStages();
        $batchParentStage = $deliverable->approval_stage ?: $batchStages[0];
        foreach ($deliverable->subtasks as $subtask) {
            $subStage = $subtask->approval_stage ?: $batchStages[0];
            if ($subStage !== $batchParentStage) {
                return $request->wantsJson()
                    ? response()->json([
                        'success' => false,
                        'message' => 'All subtasks must be at the same stage before a batch revision can be requested.'
                    ], 422)
                    : redirect()->back()->with('error', 'All subtasks must be at the same stage before a batch revision can be requested.');
            }
        }

        $allTasks = collect([$deliverable])->merge($deliverable->subtasks);

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            foreach ($allTasks as $task) {
                $task->getWorkflow()->requestRevisions($task, $validated, $imagePath, auth()->user());
            }

            \Illuminate\Support\Facades\DB::commit();
            return $request->wantsJson()
                ? response()->json(['success' => true, 'message' => 'Batch revisions requested successfully.'])
                : redirect()->back()->with('success', 'Batch revisions requested successfully.');
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return $request->wantsJson()
                ? response()->json(['success' => false, 'message' => 'Error requesting batch revisions: ' . $e->getMessage()])
                : redirect()->back()->with('error', 'Error requesting batch revisions: ' . $e->getMessage());
        }
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Deliverable $deliverable)
    {
        $user = auth()->user();

        if (!$user->isAdmin() && $user->role !== 'Brand Manager') {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['message' => 'Only Admins and Brand Managers can delete deliverables.'], 403);
            }
            abort(403);
        }
        $deliverable->delete();
        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true]);
        }
        return redirect()->back()->with('success', 'Deliverable deleted successfully.');
    }

    /**
     * Export Deliverable to DOCX
     */
    public function exportDocx(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $phpWord = new \PhpOffice\PhpWord\PhpWord();
        $section = $phpWord->addSection();

        $section->addText($deliverable->subtask_type ?? 'Standard', ['bold' => true, 'color' => '475569', 'size' => 10]);
        $section->addText($deliverable->title, ['name' => 'Helvetica', 'size' => 16, 'bold' => true, 'color' => '0055D4']);
        $section->addText('Stage: ' . $deliverable->approval_stage, ['bold' => true, 'color' => '4338ca', 'size' => 10]);
        $section->addTextBreak(1);

        if ($deliverable->revision_instructions) {
            $section->addText('REVISION REQUESTED', ['bold' => true, 'color' => 'ef4444']);
            $section->addText($deliverable->revision_instructions, ['color' => 'ef4444']);
            $section->addTextBreak(1);
        }

        if ($deliverable->notes) {
            $section->addText('MANAGER NOTES', ['bold' => true]);
            $section->addText($deliverable->notes);
            $section->addTextBreak(1);
        }

        if ($deliverable->concept) {
            $section->addText('CONCEPT', ['bold' => true]);
            $section->addText($deliverable->concept);
            $section->addTextBreak(1);
        }

        if ($deliverable->caption) {
            $section->addText('CAPTION', ['bold' => true]);
            $section->addText($deliverable->caption);
            $section->addTextBreak(1);
        }

        if ($deliverable->post_copy) {
            $section->addText('POST COPY', ['bold' => true]);
            $section->addText($deliverable->post_copy);
            $section->addTextBreak(1);
        }

        $refFiles = $deliverable->getReferenceFilesArray();
        $refUrls  = $deliverable->getReferenceUrlsArray();

        $section->addText('REFERENCE', ['bold' => true]);
        if (!empty($refUrls)) {
            foreach ($refUrls as $u) {
                $section->addLink($u, $u);
            }
        }
        if (!empty($refFiles)) {
            foreach ($refFiles as $idx => $f) {
                $fullUrl = str_starts_with($f, 'http') ? $f : asset(ltrim($f, '/'));
                $section->addLink($fullUrl, 'Attached Reference File #' . ($idx + 1));
            }
        }
        if (empty($refUrls) && empty($refFiles)) {
            $section->addText('None', ['color' => '94a3b8']);
        }
        $section->addTextBreak(1);

        $section->addText('ARTWORK', ['bold' => true]);
        if ($deliverable->final_designs) {
            $section->addLink($deliverable->final_designs, 'Attached Artwork');
        } elseif ($deliverable->final_designs_link) {
            $section->addLink($deliverable->final_designs_link, $deliverable->final_designs_link);
        } else {
            $section->addText('Pending', ['color' => '94a3b8']);
        }
        $section->addTextBreak(1);

        $section->addText('TEAM', ['bold' => true]);
        $team = [
            'Writer' => $deliverable->writer->name ?? 'Unassigned',
            'Designer' => $deliverable->designer->name ?? 'Unassigned',
            'Approver' => $deliverable->approver->name ?? 'Unassigned',
            'Brand Manager' => $deliverable->brandManager->name ?? 'Unassigned',
        ];
        foreach ($team as $role => $name) {
            $section->addText($role . ': ' . $name);
        }

        $fileName = str_replace(' ', '_', $deliverable->title) . '.docx';
        $tempFile = tempnam(sys_get_temp_dir(), 'docx');
        $objWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
        $objWriter->save($tempFile);

        return response()->download($tempFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Export Deliverable to PPTX
     */
    public function exportPpt(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $prs = new \PhpOffice\PhpPresentation\PhpPresentation();
        $this->buildPptSlide($prs->getActiveSlide(), $deliverable);

        $fileName = str_replace(' ', '_', $deliverable->title) . '.pptx';
        $tmpFile  = tempnam(sys_get_temp_dir(), 'pptx');
        \PhpOffice\PhpPresentation\IOFactory::createWriter($prs, 'PowerPoint2007')->save($tmpFile);

        return response()->download($tmpFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Batch Export Deliverables to PPTX
     */
    public function exportBatchPpt(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $deliverable->load(['subtasks.project.brand', 'subtasks.writer', 'subtasks.approver', 'subtasks.brandManager', 'subtasks.coordinator', 'subtasks.designer']);

        $deliverables = $deliverable->subtasks->isNotEmpty()
            ? $deliverable->subtasks
            : collect([$deliverable]);

        $prs = new \PhpOffice\PhpPresentation\PhpPresentation();
        $prs->removeSlideByIndex(0);

        foreach ($deliverables as $task) {
            $this->buildPptSlide($prs->createSlide(), $task);
        }

        $fileName = str_replace(' ', '_', $deliverable->title) . '_batch.pptx';
        $tmpFile  = tempnam(sys_get_temp_dir(), 'pptx');
        \PhpOffice\PhpPresentation\IOFactory::createWriter($prs, 'PowerPoint2007')->save($tmpFile);

        return response()->download($tmpFile, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Batch Export Deliverables to PDF
     */
    public function exportBatchPdf(Deliverable $deliverable)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $deliverable->load(['subtasks.project.brand', 'subtasks.writer', 'subtasks.approver', 'subtasks.brandManager', 'subtasks.coordinator', 'subtasks.designer']);

        $deliverables = $deliverable->subtasks->isNotEmpty()
            ? $deliverable->subtasks
            : collect([$deliverable]);

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('deliverables.batch_pdf', [
            'deliverables' => $deliverables,
            'parent' => $deliverable
        ]);

        $fileName = str_replace(' ', '_', $deliverable->title) . '_batch.pdf';
        return $pdf->download($fileName);
    }

    /**
     * Download an uploaded artwork/deliverable file.
     */
    public function downloadArtwork(Deliverable $deliverable, int $index)
    {
        $this->authorizeDeliverableAccess($deliverable);

        $files = $deliverable->getFinalDesignsArray();
        if (!isset($files[$index])) {
            abort(404, 'File not found');
        }
        $fileUrl = $files[$index];
        $filename = basename(parse_url($fileUrl, PHP_URL_PATH) ?? $fileUrl);

        // Check if local public storage
        if (str_contains($fileUrl, '/storage/')) {
            $relativePath = explode('/storage/', $fileUrl, 2)[1] ?? null;
            if ($relativePath && \Illuminate\Support\Facades\Storage::disk('public')->exists($relativePath)) {
                return \Illuminate\Support\Facades\Storage::disk('public')->download($relativePath, $filename);
            }
        }

        // Check if S3 storage
        try {
            $s3Path = ltrim(parse_url($fileUrl, PHP_URL_PATH), '/');
            if (\Illuminate\Support\Facades\Storage::disk('s3')->exists($s3Path)) {
                return \Illuminate\Support\Facades\Storage::disk('s3')->download($s3Path, $filename);
            }
        } catch (\Throwable $e) {}

        return redirect()->away($fileUrl);
    }

    /**
     * AI Artwork Review & Critique using Gemini Vision.
     */
    public function critiqueArtwork(Request $request, Deliverable $deliverable, \App\Services\ArtworkCritiqueService $critiqueService)
    {
        $this->authorizeDeliverableAccess($deliverable);

        if (!\App\Services\FeatureManager::isAiFeaturesEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'AI features are currently disabled in system settings.',
            ], 403);
        }

        $artworkUrl = $request->input('artwork_url');
        $result = $critiqueService->critiqueArtwork($deliverable, $artworkUrl);

        return response()->json($result);
    }

    /**
     * Resolve a stored image URL to an absolute local filesystem path.
     * Checks local storage disks first to prevent loopbacks, and applies
     * SSRF validation before attempting to fetch any remote images.
     */
    private function pptLocalImagePath(?string $url): ?string
    {
        if (!$url) return null;
        if (is_string($url) && str_starts_with(trim($url), '[')) {
            $arr = json_decode($url, true);
            $url = is_array($arr) ? ($arr[0] ?? null) : $url;
        }
        if (!$url || !is_string($url)) return null;
        if (!preg_match('/\.(jpg|jpeg|png|gif|webp)(\?.*)?$/i', $url)) return null;

        // Legacy / local storage: /storage/... or http(s)://domain/storage/...
        if (preg_match('#/storage/(.+?)(\?.*)?$#i', $url, $m)) {
            $abs = storage_path('app/public/' . $m[1]);
            if (file_exists($abs)) return $abs;
        }

        // Relative path check: /references/..., /artwork/..., /brand_logos/..., /briefs/...
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            $abs = public_path(ltrim($url, '/'));
            if (file_exists($abs)) return $abs;
        }

        // Direct local filesystem path fallback
        if (file_exists($url)) return $url;

        // Remote URL (e.g. S3 or external CDN)
        if (str_starts_with($url, 'http')) {
            if (!$this->isSafeRemoteUrl($url)) {
                \Illuminate\Support\Facades\Log::warning("SSRF blocked attempt to fetch: {$url}");
                return null;
            }

            $ctx = stream_context_create([
                'http' => [
                    'timeout' => 5,
                    'follow_location' => 1,
                    'max_redirects' => 3,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ]
            ]);

            $content = @file_get_contents($url, false, $ctx);
            if ($content && strlen($content) <= 25 * 1024 * 1024) {
                $ext = preg_match('/\.([a-z0-9]+)(?:[\?#]|$)/i', $url, $m) ? strtolower($m[1]) : 'png';
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
                    $ext = 'png';
                }
                $tmpFile = tempnam(sys_get_temp_dir(), 'pptimg_') . '.' . $ext;
                file_put_contents($tmpFile, $content);
                return $tmpFile;
            }
            return null;
        }

        return null;
    }

    /**
     * Build a single professional deliverable slide.
     * Layout: blue header bar → left text column + right image column.
     */
    private function buildPptSlide(\PhpOffice\PhpPresentation\Slide $slide, $task): void
    {
        $color = fn(string $hex) => new \PhpOffice\PhpPresentation\Style\Color($hex);
        $Fill  = \PhpOffice\PhpPresentation\Style\Fill::class;
        $Border = \PhpOffice\PhpPresentation\Style\Border::class;

        $refFiles = $task->getReferenceFilesArray();
        $refUrls  = $task->getReferenceUrlsArray();

        $refPaths = [];
        foreach ($refFiles as $rf) {
            $p = $this->pptLocalImagePath($rf);
            if ($p) $refPaths[] = $p;
        }

        $artFiles = $task->getFinalDesignsArray();
        if (empty($artFiles) && !empty($task->final_designs)) {
            $artFiles = [$task->final_designs];
        }

        $artPaths = [];
        foreach ($artFiles as $af) {
            $p = $this->pptLocalImagePath($af);
            if ($p) $artPaths[] = $p;
        }

        $hasArt = !empty($artPaths);
        $hasRef = !empty($refPaths);
        $hasImages = $hasArt || $hasRef;

        // Slide canvas (px, 96dpi, default 4:3 = 960×720)
        $SW = 960; $SH = 720;
        $headerH = 72; $footerH = 22;
        $contentY = $headerH + 16;
        $contentH = $SH - $headerH - $footerH - 24;

        // Column widths - Text on left, Image on right
        $textX = 24;
        $textW = $hasImages ? 450 : ($SW - 48);

        $imgX  = $hasImages ? ($textX + $textW + 32) : 0;
        $imgW  = $hasImages ? ($SW - $imgX - 24) : 0;

        // ── 1. Slide canvas background ───────────────────────────
        $slideBg = $slide->createRichTextShape()
            ->setHeight($SH)->setWidth($SW)->setOffsetX(0)->setOffsetY(0);
        $slideBg->getFill()->setFillType($Fill::FILL_SOLID)->setStartColor($color('FFF8FAFC'));
        $slideBg->getBorder()->setLineStyle($Border::LINE_NONE);
        $slideBg->createTextRun('')->getFont()->setSize(1)->setColor($color('FFF8FAFC'));

        // ── 2. White header background ───────────────────────────
        $hdrBg = $slide->createRichTextShape()
            ->setHeight($headerH)->setWidth($SW)->setOffsetX(0)->setOffsetY(0);
        $hdrBg->getFill()->setFillType($Fill::FILL_SOLID)
              ->setStartColor($color('FFFFFFFF'));
        $hdrBg->getBorder()->setLineStyle($Border::LINE_NONE);
        $hdrBg->createTextRun('')->getFont()->setSize(1)->setColor($color('FFFFFFFF'));

        // Bottom border line for header
        $hdrLine = $slide->createRichTextShape()
            ->setHeight(1)->setWidth($SW)->setOffsetX(0)->setOffsetY($headerH - 1);
        $hdrLine->getFill()->setFillType($Fill::FILL_SOLID)
                ->setStartColor($color('FFE2E8F0'));
        $hdrLine->getBorder()->setLineStyle($Border::LINE_NONE);
        $hdrLine->createTextRun('')->getFont()->setSize(1)->setColor($color('FFE2E8F0'));

        // ── 3. Loops Logo (Top-Right of Header) ──────────────────
        $logoPath = public_path('LoopsBlack.png');
        if (file_exists($logoPath)) {
            $logoH = 44;
            $logoW = 120; // max width
            [$origLogoW, $origLogoH] = @getimagesize($logoPath) ?: [1, 1];
            if ($origLogoW > 0 && $origLogoH > 0) {
                $logoRatio = $origLogoW / $origLogoH;
                $logoFitH = min($logoH, (int)($logoW / $logoRatio));
                $logoFitW = min($logoW, (int)($logoFitH * $logoRatio));
            } else {
                $logoFitW = $logoW;
                $logoFitH = $logoH;
            }
            
            $logoX = $SW - $logoFitW - 24;
            $logoY = (int) (($headerH - $logoFitH) / 2);
            
            $logoDrawing = new \PhpOffice\PhpPresentation\Shape\Drawing\File();
            $logoDrawing->setName('Loops Logo')
                        ->setPath($logoPath)
                        ->setWidth($logoFitW)
                        ->setHeight($logoFitH)
                        ->setOffsetX($logoX)
                        ->setOffsetY($logoY);
            $slide->addShape($logoDrawing);
        }

        // ── 4. Header text (dark slate colors) ───────────────────
        $hdr = $slide->createRichTextShape()
            ->setHeight($headerH - 8)->setWidth($SW - 200)->setOffsetX(24)->setOffsetY(20);
        $hdr->getBorder()->setLineStyle($Border::LINE_NONE);

        $run = $hdr->createTextRun($task->title);
        $run->getFont()->setName('Poppins')->setBold(true)->setSize(24)->setColor($color('FF0F172A'));

        // ── 5. Column divider ────────────────────────────────────
        if ($hasImages) {
            $div = $slide->createRichTextShape()
                ->setHeight($contentH)->setWidth(1)->setOffsetX($textX + $textW + 16)->setOffsetY($contentY);
            $div->getFill()->setFillType($Fill::FILL_SOLID)
                ->setStartColor($color('FFE2E8F0'));
            $div->getBorder()->setLineStyle($Border::LINE_NONE);
            $div->createTextRun('')->getFont()->setSize(1)->setColor($color('FFE2E8F0'));
        }

        // ── 6. Image Section (Right Column - Separated Artwork & References) ──
        if ($hasImages) {
            $renderGrid = function(int $boxX, int $boxY, int $boxW, int $boxH, array $paths, string $prefix) use ($slide) {
                $count = count($paths);
                if ($count === 0 || $boxW <= 0 || $boxH <= 0) return;

                if ($count == 1) {
                    $cols = 1; $rows = 1;
                } elseif ($count == 2) {
                    $cols = ($boxW >= $boxH * 1.1) ? 2 : 1;
                    $rows = ($cols == 2) ? 1 : 2;
                } elseif ($count <= 4) {
                    $cols = 2; $rows = (int)ceil($count / 2);
                } else {
                    $cols = 3; $rows = (int)ceil($count / 3);
                }

                $gap = 10;
                $slotW = (int)(($boxW - (($cols - 1) * $gap)) / $cols);
                $slotH = (int)(($boxH - (($rows - 1) * $gap)) / $rows);

                foreach ($paths as $idx => $imgPath) {
                    $r = (int)($idx / $cols);
                    $c = $idx % $cols;

                    $posX = $boxX + ($c * ($slotW + $gap));
                    $posY = $boxY + ($r * ($slotH + $gap));

                    [$origW, $origH] = @getimagesize($imgPath) ?: [1, 1];
                    if ($origW > 0 && $origH > 0) {
                        $ratio = $origW / $origH;
                        if (($slotW / $ratio) <= $slotH) {
                            $fitW = $slotW;
                            $fitH = (int)($slotW / $ratio);
                        } else {
                            $fitH = $slotH;
                            $fitW = (int)($fitH * $ratio);
                        }
                    } else {
                        $fitW = $slotW;
                        $fitH = $slotH;
                    }

                    $offX = $posX + (int)(($slotW - $fitW) / 2);
                    $offY = $posY + (int)(($slotH - $fitH) / 2);

                    $drawing = new \PhpOffice\PhpPresentation\Shape\Drawing\File();
                    $drawing->setName($prefix . '_' . $idx)->setPath($imgPath)
                            ->setWidth($fitW)->setHeight($fitH)
                            ->setOffsetX($offX)->setOffsetY($offY);
                    $slide->addShape($drawing);
                }
            };

            if ($hasArt && $hasRef) {
                // Split right column into 2 clearly separated sections
                $topH = (int)($contentH * 0.54);
                $botH = $contentH - $topH - 20;

                // 1. FINAL ARTWORK Header & Grid
                $lblArt = $slide->createRichTextShape()
                    ->setHeight(18)->setWidth($imgW)->setOffsetX($imgX)->setOffsetY($contentY);
                $lblArt->getBorder()->setLineStyle($Border::LINE_NONE);
                $artTitle = count($artPaths) > 1 ? 'FINAL ARTWORK (' . count($artPaths) . ')' : 'FINAL ARTWORK';
                $artRun = $lblArt->createTextRun($artTitle);
                $artRun->getFont()->setName('Poppins')->setBold(true)->setSize(11)->setColor($color('FF0F172A'));

                $renderGrid($imgX, $contentY + 22, $imgW, $topH - 26, $artPaths, 'FinalArt');

                // 2. REFERENCE IMAGES Header & Grid
                $refStartY = $contentY + $topH + 8;
                $lblRef = $slide->createRichTextShape()
                    ->setHeight(18)->setWidth($imgW)->setOffsetX($imgX)->setOffsetY($refStartY);
                $lblRef->getBorder()->setLineStyle($Border::LINE_NONE);
                $refTitle = count($refPaths) > 1 ? 'REFERENCE IMAGES (' . count($refPaths) . ')' : 'REFERENCE IMAGE';
                $refRun = $lblRef->createTextRun($refTitle);
                $refRun->getFont()->setName('Poppins')->setBold(true)->setSize(11)->setColor($color('FF0F172A'));

                $renderGrid($imgX, $refStartY + 22, $imgW, $botH - 26, $refPaths, 'RefImage');
            } elseif ($hasArt) {
                // Final Artwork ONLY
                $lblArt = $slide->createRichTextShape()
                    ->setHeight(18)->setWidth($imgW)->setOffsetX($imgX)->setOffsetY($contentY);
                $lblArt->getBorder()->setLineStyle($Border::LINE_NONE);
                $artTitle = count($artPaths) > 1 ? 'FINAL ARTWORK (' . count($artPaths) . ')' : 'FINAL ARTWORK';
                $artRun = $lblArt->createTextRun($artTitle);
                $artRun->getFont()->setName('Poppins')->setBold(true)->setSize(11)->setColor($color('FF0F172A'));

                $renderGrid($imgX, $contentY + 24, $imgW, $contentH - 28, $artPaths, 'FinalArt');
            } elseif ($hasRef) {
                // Reference Images ONLY
                $lblRef = $slide->createRichTextShape()
                    ->setHeight(18)->setWidth($imgW)->setOffsetX($imgX)->setOffsetY($contentY);
                $lblRef->getBorder()->setLineStyle($Border::LINE_NONE);
                $refTitle = count($refPaths) > 1 ? 'REFERENCE IMAGES (' . count($refPaths) . ')' : 'REFERENCE IMAGE';
                $refRun = $lblRef->createTextRun($refTitle);
                $refRun->getFont()->setName('Poppins')->setBold(true)->setSize(11)->setColor($color('FF0F172A'));

                $renderGrid($imgX, $contentY + 24, $imgW, $contentH - 28, $refPaths, 'RefImage');
            }
        }

        // ── 7. Text sections (Left column) with clean cards ──────
        $offsetY = $contentY;
        $maxBottom = $SH - $footerH - 12;

        $addSection = function(string $label, ?string $content) use (
            $slide, $textX, $textW, &$offsetY, $maxBottom, $color, $Fill, $Border
        ) {
            if (!$content || trim($content) === '') return;
            if ($offsetY >= $maxBottom) return;

            // Section label
            $lbl = $slide->createRichTextShape()
                ->setHeight(18)->setWidth($textW)->setOffsetX($textX)->setOffsetY($offsetY);
            $lbl->getBorder()->setLineStyle($Border::LINE_NONE);
            $lr = $lbl->createTextRun($label);
            $lr->getFont()->setName('Poppins')->setBold(true)->setSize(11)->setColor($color('FF0F172A'));
            $offsetY += 22;

            // Content card block
            // Clean up HTML before displaying
            $cleanContent = $content;
            
            // Convert breaks and block ends to newlines
            $cleanContent = str_ireplace(['</p>', '</div>', '<br>', '<br/>', '<br />'], "\n", $cleanContent);
            
            // Handle ordered lists by numbering them sequentially within each <ol>
            $cleanContent = preg_replace_callback('/<ol[^>]*>(.*?)<\/ol>/is', function($matches) {
                $count = 1;
                return preg_replace_callback('/<li[^>]*data-list="ordered"[^>]*>/i', function($m2) use (&$count) {
                    return ($count++) . ". ";
                }, $matches[1]);
            }, $cleanContent);

            // Quill rich text editor uses data-list="bullet" and data-list="ordered" (if no <ol> wrapper)
            $cleanContent = preg_replace('/<li[^>]*data-list="bullet"[^>]*>/i', "• ", $cleanContent);
            $cleanContent = preg_replace('/<li[^>]*data-list="ordered"[^>]*>/i', "1. ", $cleanContent); // Fallback if no <ol>
            $cleanContent = preg_replace('/<li[^>]*>/i', "• ", $cleanContent); // fallback
            $cleanContent = str_ireplace('</li>', "\n", $cleanContent);
            
            $cleanContent = strip_tags($cleanContent);
            $cleanContent = html_entity_decode($cleanContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            // Remove multiple consecutive newlines and trim
            $cleanContent = preg_replace("/\n\s*\n+/", "\n", $cleanContent);
            $cleanContent = trim($cleanContent);

            // Do not truncate text for client presentations
            $excerpt = $cleanContent;
            
            // Calculate lines based on explicit newlines plus word wrap estimate
            $explicitLines = substr_count($excerpt, "\n") + 1;
            $wordWrapLines = (int) ceil(mb_strlen(str_replace("\n", "", $excerpt)) / 70);
            $lines = max($explicitLines, $wordWrapLines);

            // Allow the block to grow to fit the text, up to the remaining slide height
            $blockH   = (int)($lines * 16) + 24;
            $blockH   = min($blockH, $maxBottom - $offsetY);
            if ($blockH < 16) return;

            $blk = $slide->createRichTextShape()
                ->setHeight($blockH)->setWidth($textW)->setOffsetX($textX)->setOffsetY($offsetY);
            
            // Styled card container
            $blk->getFill()->setFillType($Fill::FILL_NONE);
            $blk->getBorder()->setLineStyle($Border::LINE_NONE);

            $parts = explode("\n", $excerpt);
            foreach ($parts as $idx => $part) {
                if ($idx > 0) {
                    $blk->createBreak();
                }
                if ($part !== '') {
                    $run = $blk->createTextRun($part);
                    // Increased font size for better client presentation readability
                    $run->getFont()->setName('Poppins')->setSize(11)->setColor($color('FF334155'));
                }
            }
            
            $blk->getActiveParagraph()->getAlignment()->setMarginLeft(0)->setMarginTop(0)->setMarginRight(0);

            $offsetY += $blockH + 16;
        };

        // Client presentation layout fields
        $addSection('CONCEPT',      $task->concept);
        $addSection('CAPTION',      $task->caption);
        $addSection('COPY',         $task->post_copy ?: ($task->subtask_copy ?? null));

        // Helper to detect if a file or URL is a video
        $isVideo = function(string $url): bool {
            if (preg_match('/\.(mp4|mov|avi|webm|mkv|m4v|wmv|flv)(\?.*)?$/i', $url)) {
                return true;
            }
            if (preg_match('/(youtube\.com|youtu\.be|vimeo\.com|loom\.com|tiktok\.com|wistia\.com)/i', $url)) {
                return true;
            }
            return false;
        };

        // Helper to detect if a file or URL is a static image
        $isImage = function(string $url): bool {
            return (bool) preg_match('/\.(jpg|jpeg|png|gif|webp|svg)(\?.*)?$/i', $url);
        };

        // Compact link renderer: small, elegant, clickable, saves vertical space
        $addLinksSection = function(string $label, array $links) use (
            $slide, $textX, $textW, &$offsetY, $maxBottom, $color, $Fill, $Border
        ) {
            $cleanLinks = array_values(array_unique(array_filter(array_map('trim', $links))));
            if (empty($cleanLinks)) return;
            if ($offsetY >= $maxBottom - 20) return;

            // Section label (small, sleek uppercase)
            $lbl = $slide->createRichTextShape()
                ->setHeight(14)->setWidth($textW)->setOffsetX($textX)->setOffsetY($offsetY);
            $lbl->getBorder()->setLineStyle($Border::LINE_NONE);
            $lr = $lbl->createTextRun($label);
            $lr->getFont()->setName('Poppins')->setBold(true)->setSize(9)->setColor($color('FF0F172A'));
            $offsetY += 16;

            // Calculate height for links at 8.5pt font (approx 75 chars per line)
            $totalLines = 0;
            foreach ($cleanLinks as $url) {
                $totalLines += max(1, (int) ceil(mb_strlen($url) / 75));
            }
            $blockH = ($totalLines * 13) + (count($cleanLinks) * 2);
            $blockH = min($blockH, $maxBottom - $offsetY);
            if ($blockH < 12) return;

            $blk = $slide->createRichTextShape()
                ->setHeight($blockH)->setWidth($textW)->setOffsetX($textX)->setOffsetY($offsetY);
            $blk->getFill()->setFillType($Fill::FILL_NONE);
            $blk->getBorder()->setLineStyle($Border::LINE_NONE);

            foreach ($cleanLinks as $idx => $url) {
                if ($idx > 0) {
                    $blk->createBreak();
                }
                $run = $blk->createTextRun($url);
                $run->getFont()->setName('Poppins')->setSize(9)->setColor($color('FF0284C7'));
                $run->getFont()->setUnderline(\PhpOffice\PhpPresentation\Style\Font::UNDERLINE_SINGLE);
                $targetUrl = preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
                $run->setHyperlink(new \PhpOffice\PhpPresentation\Shape\Hyperlink($targetUrl, $url));
            }

            $blk->getActiveParagraph()->getAlignment()->setMarginLeft(0)->setMarginTop(0)->setMarginRight(0);
            $offsetY += $blockH + 8;
        };

        // 1. Collect Video Links (from artwork files, design links, and references)
        $videoLinks = [];
        foreach ($artFiles as $af) {
            if ($isVideo($af)) {
                $videoLinks[] = str_starts_with($af, 'http') ? $af : asset(ltrim($af, '/'));
            }
        }
        foreach ($refFiles as $rf) {
            if ($isVideo($rf)) {
                $videoLinks[] = str_starts_with($rf, 'http') ? $rf : asset(ltrim($rf, '/'));
            }
        }

        // 2. Collect Final Design Links (web links and video URLs)
        $finalDesignLinks = $task->getFinalDesignsUrlsArray();
        $designWebLinks = [];
        foreach ($finalDesignLinks as $fdl) {
            $fdl = trim($fdl);
            if (!$fdl) continue;
            // If image and already visible on the slide, do not show link
            if ($isImage($fdl) && $hasArt) {
                continue;
            }
            if ($isVideo($fdl)) {
                $videoLinks[] = $fdl;
            } else {
                $designWebLinks[] = $fdl;
            }
        }

        // Fallback for final artwork files: only if artwork is NOT visible on the slide
        if (!$hasArt && !empty($artFiles)) {
            $fallbackArt = [];
            foreach ($artFiles as $af) {
                if (!$isVideo($af)) {
                    $fallbackArt[] = str_starts_with($af, 'http') ? $af : asset(ltrim($af, '/'));
                }
            }
            if (!empty($fallbackArt)) {
                $designWebLinks = array_merge($designWebLinks, $fallbackArt);
            }
        }

        // 3. Collect Reference Links (web links and video URLs)
        $refWebLinks = [];
        foreach ($refUrls as $ru) {
            $ru = trim($ru);
            if (!$ru) continue;
            if ($isImage($ru) && $hasRef) {
                continue;
            }
            if ($isVideo($ru)) {
                $videoLinks[] = $ru;
            } else {
                $refWebLinks[] = $ru;
            }
        }

        // Deduplicate links across categories
        $videoLinks = array_values(array_unique($videoLinks));
        $designWebLinks = array_values(array_unique(array_diff($designWebLinks, $videoLinks)));
        $refWebLinks = array_values(array_unique(array_diff($refWebLinks, $videoLinks, $designWebLinks)));

        // Output sections compactly:
        if (!empty($refWebLinks)) {
            $addLinksSection(count($refWebLinks) > 1 ? 'REFERENCE LINKS' : 'REFERENCE LINK', $refWebLinks);
        }

        if (!empty($designWebLinks)) {
            $addLinksSection(count($designWebLinks) > 1 ? 'FINAL DESIGNS LINKS' : 'FINAL DESIGNS LINK', $designWebLinks);
        }

        if (!empty($videoLinks)) {
            $addLinksSection(count($videoLinks) > 1 ? 'VIDEO LINKS' : 'VIDEO LINK', $videoLinks);
        }

        // ── 8. Footer bar ────────────────────────────────────────
        $ftrBg = $slide->createRichTextShape()
            ->setHeight($footerH)->setWidth($SW)->setOffsetX(0)->setOffsetY($SH - $footerH);
        $ftrBg->getFill()->setFillType($Fill::FILL_SOLID)->setStartColor($color('FFFFFFFF'));
        $ftrBg->getBorder()->setLineStyle($Border::LINE_NONE);
        $ftrBg->createTextRun('')->getFont()->setSize(1)->setColor($color('FFFFFFFF'));
    }

    private function deletePhysicalFile(?string $path): void
    {
        if (!$path) return;
        if (preg_match('#/(artwork|references|briefs|brand_logos|revision_images)/([^/?]+)(?:\?.*)?$#', $path, $m)) {
            try { \Illuminate\Support\Facades\Storage::disk('s3')->delete($m[1] . '/' . $m[2]); } catch(\Throwable $e) {}
        } else if (str_starts_with($path, '/references/') || str_starts_with($path, '/artwork/')) {
            $folder = str_starts_with($path, '/references/') ? 'references' : 'artwork';
            $filename = basename(parse_url($path, PHP_URL_PATH));
            $allowedDir = realpath(public_path($folder));
            $fullPath = public_path($folder . '/' . $filename);
            $realPath = realpath($fullPath);
            if ($realPath && $allowedDir && str_starts_with($realPath, $allowedDir)) {
                @unlink($realPath);
            }
        }
    }

    /**
     * Quick-store a new deliverable from the Campaign/Pitch Kanban board.
     */
    public function quickStoreCampaignKanban(Request $request, Project $project)
    {
        // Strict isolation: only campaign and pitch projects can use this
        if (!in_array($project->workflow_type, ['campaign', 'pitch'])) {
            return response()->json(['success' => false, 'message' => 'Quick store is only available for campaign and pitch projects.'], 403);
        }

        $user = auth()->user();
        $canCreate = $user && (
            $user->isAdmin() ||
            in_array($user->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager', 'Approver', 'Approver Coordinator']) ||
            $project->lead_id == $user->id ||
            $project->brand_manager_id == $user->id ||
            $project->approver_id == $user->id
        );
        if (!$canCreate) {
            return response()->json(['success' => false, 'message' => 'Only Managers and Approvers can create deliverables.'], 403);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'status' => 'nullable|string|in:To Do,In Progress,Approval Stage,Done,To commence,Completed,Review,Approval',
            'post_type' => 'nullable|string|max:100',
            'writer_id' => 'nullable|exists:users,id',
            'approver_id' => 'nullable|exists:users,id',
            'deadline' => 'nullable|date',
            'priority' => 'nullable|string|in:Low,Medium,High Priority,Urgent,High',
        ]);

        $status = $validated['status'] ?? 'To Do';
        if ($status === 'To commence') $status = 'To Do';
        if ($status === 'Completed') $status = 'Done';
        if (in_array($status, ['Review', 'Approval'])) $status = 'Approval Stage';

        $postType = $validated['post_type'] ?? 'Outlines';
        $normType = strtolower(trim($postType));
        $isOutline = in_array($normType, ['outlines', 'outline']);
        $stage = $isOutline ? 'Coordinator' : 'Assign';

        $assignee = !empty($validated['writer_id']) ? User::find($validated['writer_id']) : null;
        $coordId = null;
        $writerId = null;

        if ($isOutline) {
            $coordId = !empty($validated['coordinator_id']) 
                ? (int) $validated['coordinator_id'] 
                : ($assignee?->id ?? $project->coordinator_id);
            if ($coordId && !$assignee) {
                $assignee = User::find($coordId);
            }
        } else {
            $writerId = $assignee?->id;
        }

        $assigneeName = $assignee?->name ?? 'Unassigned';

        $bmId = $project->brand_manager_id;
        if (!$bmId && in_array(auth()->user()->role, ['Brand Manager', 'Operations Manager'])) {
            $bmId = auth()->id();
        }

        $approverId = !empty($validated['approver_id']) 
            ? (int) $validated['approver_id'] 
            : ($project->approver_id ?? $bmId);

        $deliverable = Deliverable::create([
            'project_id' => $project->id,
            'created_by' => auth()->id(),
            'title' => $validated['title'],
            'status' => $status,
            'priority' => $validated['priority'] ?? 'Medium',
            'post_type' => $postType,
            'coordinator_id' => $coordId,
            'writer_id' => $writerId,
            'approver_id' => $approverId,
            'assignee_name' => $assigneeName,
            'deadline' => $validated['deadline'] ?? $project->deadline,
            'approval_stage' => $stage,
            'progress_percent' => ($status === 'Done') ? 100 : 0,
            'task_type' => 'Deliverable',
            'brand_manager_id' => $bmId,
        ]);

        $deliverable->load(['writer', 'brandManager', 'approver', 'designer', 'coordinator']);

        if ($assignee) {
            try {
                $roleLabel = $isOutline ? 'coordinator' : 'assignee';
                $assignee->notify(new \App\Notifications\DeliverableUpdated(
                    $deliverable,
                    "assigned you as {$roleLabel} to deliverable **{$deliverable->title}**",
                    'assignment',
                    auth()->user()
                ));
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Campaign deliverable quickStore assignment notification error: ' . $e->getMessage());
            }
        }

        try {
            \App\Events\DeliverablesUpdated::dispatch($project->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliverablesUpdated broadcast error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => 'Deliverable created successfully.',
            'deliverable' => $deliverable,
        ]);
    }

    /**
     * Quick update deliverable inline on Campaign/Pitch Kanban board.
     */
    public function quickUpdateCampaignKanban(Request $request, Deliverable $deliverable)
    {
        $project = $deliverable->project;
        if (!$project || !in_array($project->workflow_type, ['campaign', 'pitch'])) {
            return response()->json(['success' => false, 'message' => 'Quick update is only available for campaign and pitch projects.'], 403);
        }

        $user = auth()->user();
        $isSuperAdmin = $user && $user->isAdmin();
        $isAdmin = $user && ($isSuperAdmin || in_array($user->role, ['Admin', 'Owner', 'Operations Manager']));
        $assignedUserId = $deliverable->writer_id ?: ($deliverable->designer_id ?: ($deliverable->coordinator_id ?: null));
        $hasAssignee = !empty($assignedUserId);
        $isAssignedPerson = ($assignedUserId && (int) $user->id === (int) $assignedUserId) ||
                            ($deliverable->assignee_name && $deliverable->assignee_name === $user->name);

        // Once the deliverable is assigned to a person, only assigned person and admin has accessibility to make changes
        if ($hasAssignee) {
            $canModify = $isAdmin || $isAssignedPerson;
        } else {
            $isCreator = $user && ((int) $user->id === (int) $deliverable->effective_creator_id);
            $isOutlineCoordinator = $deliverable->isOutline() && (
                (int) $deliverable->coordinator_id === (int) $user->id ||
                ($project && (int) $project->coordinator_id === (int) $user->id) ||
                $user->role === 'Coordinator'
            );
            $canModify = $isAdmin ||
                $isCreator ||
                $isOutlineCoordinator ||
                in_array($user->role, ['Brand Manager', 'Approver', 'Approver Coordinator']) ||
                $project->lead_id == $user->id ||
                $project->brand_manager_id == $user->id ||
                $project->approver_id == $user->id;
        }

        if (!$canModify) {
            return response()->json([
                'success' => false, 
                'message' => 'Once a deliverable is assigned, only the assigned person and administrators can make changes to it.'
            ], 403);
        }

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'post_type' => 'nullable|string|max:100',
            'writer_id' => 'nullable',
            'approver_id' => 'nullable',
            'deadline' => 'nullable|date',
            'designer_deadline' => 'nullable|date',
            'priority' => 'nullable|string|in:Low,Medium,High Priority,Urgent,High',
            'concept' => 'nullable|string',
            'notes' => 'nullable|string',
            'reason' => 'nullable|string|max:500',
            'reassignment_reason' => 'nullable|string|max:500',
        ]);

        $isCreator = $user && ((int) $user->id === (int) $deliverable->effective_creator_id);
        if (!$isAdmin && !$isCreator) {
            if (($request->has('concept') && ($validated['concept'] ?? null) !== $deliverable->concept) ||
                ($request->has('notes') && ($validated['notes'] ?? null) !== $deliverable->notes)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the person who created this deliverable can edit its brief/description.'
                ], 403);
            }
        }

        $deliverable->title = $validated['title'];
        if (array_key_exists('concept', $validated)) {
            $deliverable->concept = \App\Services\HtmlSanitizer::clean($validated['concept']);
        }
        if (array_key_exists('notes', $validated)) {
            $deliverable->notes = \App\Services\HtmlSanitizer::clean($validated['notes']);
        }
        // Once a deliverable is set for a task type it cannot be changed
        if (array_key_exists('post_type', $validated) && !empty($validated['post_type']) && empty($deliverable->post_type)) {
            $deliverable->post_type = $validated['post_type'];
        }
        if (array_key_exists('priority', $validated) && !empty($validated['priority'])) {
            $deliverable->priority = $validated['priority'];
        }
        if (array_key_exists('deadline', $validated)) {
            if (!empty($validated['deadline'])) {
                $deliverable->deadline = $validated['deadline'];
            } else {
                $deliverable->deadline = null;
            }
        }
        if (array_key_exists('designer_deadline', $validated)) {
            $deliverable->designer_deadline = !empty($validated['designer_deadline']) ? $validated['designer_deadline'] : null;
        }

        $role = strtolower(trim((string) ($user?->role ?? '')));
        $isApproverRole = in_array($role, ['approver', 'approver coordinator']) 
            || ((int) $deliverable->approver_id === (int) $user?->id)
            || ($project && (int) $project->approver_id === (int) $user?->id);
        $isBrandManagerRole = ($role === 'brand manager')
            || ($project && (int) $project->brand_manager_id === (int) $user?->id);
        $isCoordinatorRole = in_array($role, ['coordinator'])
            || ((int) $deliverable->coordinator_id === (int) $user?->id)
            || ($project && (int) $project->coordinator_id === (int) $user?->id);

        $isOutline = $deliverable->isOutline();

        $canReassignThis = $isSuperAdmin 
            || in_array($role, ['admin', 'owner', 'operations manager'])
            || $isBrandManagerRole
            || $isApproverRole
            || ($isOutline && $isCoordinatorRole);

        $previousAssigneeId = $deliverable->writer_id ?: ($deliverable->designer_id ?: $deliverable->coordinator_id);
        $newAssignee = null;
        $isNewlyAssigned = false;

        if (array_key_exists('writer_id', $validated)) {
            // Reassigning an already assigned deliverable requires Approver, Brand Manager, Coordinator (for outline), or Admin
            if ($previousAssigneeId && !$canReassignThis) {
                $requestedWriterId = !empty($validated['writer_id']) && is_numeric($validated['writer_id']) ? (int) $validated['writer_id'] : null;
                if ($requestedWriterId !== (int) $previousAssigneeId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized. Reassigning deliverables can only be done by an Approver, Brand Manager, Coordinator, or Administrator.'
                    ], 403);
                }
            }

            if (!empty($validated['writer_id']) && is_numeric($validated['writer_id'])) {
                $assignee = User::find($validated['writer_id']);
                $isAssigningDesigner = $isOutline && (
                    $deliverable->approval_stage === 'Coordinator' ||
                    empty($deliverable->designer_id) ||
                    strtolower($assignee?->role ?? '') === 'designer'
                );

                if ($isAssigningDesigner) {
                    $deliverable->designer_id = $assignee?->id;
                    $deliverable->assignee_name = $assignee?->name ?? 'Unassigned';
                    $deliverable->approval_stage = 'Designer';
                    if ($assignee && $assignee->id != $previousAssigneeId) {
                        $newAssignee = $assignee;
                        $isNewlyAssigned = true;
                        DeliverableReassignment::create([
                            'deliverable_id' => $deliverable->id,
                            'role' => 'designer',
                            'from_user_id' => $previousAssigneeId,
                            'to_user_id' => $assignee->id,
                            'reassigned_by_user_id' => $user->id,
                            'reason' => $request->input('reassignment_reason') ?: $request->input('reason') ?: null,
                        ]);
                    }
                } else {
                    $deliverable->writer_id = $assignee?->id;
                    $deliverable->assignee_name = $assignee?->name ?? 'Unassigned';
                    if ($assignee && $assignee->id != $previousAssigneeId) {
                        $newAssignee = $assignee;
                        $isNewlyAssigned = true;
                        if ($previousAssigneeId) {
                            DeliverableReassignment::create([
                                'deliverable_id' => $deliverable->id,
                                'role' => 'writer',
                                'from_user_id' => $previousAssigneeId,
                                'to_user_id' => $assignee->id,
                                'reassigned_by_user_id' => $user->id,
                                'reason' => $request->input('reassignment_reason') ?: $request->input('reason') ?: null,
                            ]);
                        }
                    }
                }
            } else {
                $deliverable->writer_id = null;
                $deliverable->designer_id = null;
                $deliverable->assignee_name = 'Unassigned';
            }
        }
        if (array_key_exists('approver_id', $validated)) {
            if (!empty($validated['approver_id']) && is_numeric($validated['approver_id'])) {
                $deliverable->approver_id = (int) $validated['approver_id'];
            } else {
                $deliverable->approver_id = null;
            }
        }

        $deliverable->save();
        $deliverable->load(['writer', 'brandManager', 'approver', 'designer', 'coordinator']);

        $message = 'Deliverable updated successfully.';
        if ($isNewlyAssigned && $newAssignee) {
            try {
                $roleLabel = ($isOutline && $deliverable->approval_stage === 'Designer') ? 'designer' : 'assignee';
                $newAssignee->notify(new \App\Notifications\DeliverableUpdated(
                    $deliverable,
                    "assigned you as {$roleLabel} to deliverable **{$deliverable->title}**",
                    'assignment',
                    auth()->user()
                ));
                $message = "Assigned to {$newAssignee->name}. Assignment email sent.";
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Campaign deliverable assignment notification error: ' . $e->getMessage());
                $message = "Assigned to {$newAssignee->name}.";
            }
        }

        try {
            \App\Events\DeliverablesUpdated::dispatch($project->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliverablesUpdated broadcast error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'deliverable' => $deliverable,
        ]);
    }

    /**
     * Send deliverable to a Further Approver in Campaign and Pitch Kanban flows.
     * Retains deliverable in the Approval Stage while routing authority to the chosen further approver.
     */
    public function sendToFurtherApproverKanban(Request $request, Deliverable $deliverable)
    {
        $project = $deliverable->project;
        if (!$project || !in_array($project->workflow_type, ['campaign', 'pitch'])) {
            return response()->json(['success' => false, 'message' => 'This action is restricted to Campaign and Pitch projects.'], 403);
        }

        $user = auth()->user();
        $isSuperAdmin = $user && $user->isAdmin();
        $isAdminOrManager = $user && (
            $isSuperAdmin || 
            in_array($user->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager']) ||
            $project->brand_manager_id == $user->id
        );

        $currentApproverId = $deliverable->approver_id ?: ($project->approver_id ?: null);
        $isDesignatedApprover = ($currentApproverId && $user && (int)$user->id === (int)$currentApproverId);

        if (!$isAdminOrManager && !$isDesignatedApprover) {
            return response()->json([
                'success' => false,
                'message' => 'Only the assigned approver or project managers can send this deliverable to a further approver.',
            ], 403);
        }

        $statusLower = strtolower(trim($deliverable->status ?? ''));
        $isInApproval = in_array($statusLower, ['approval stage', 'approval', 'review', 'under review']);
        if (!$isInApproval) {
            return response()->json([
                'success' => false,
                'message' => 'Deliverables can only be sent to a further approver while in the Approval Stage.',
            ], 422);
        }

        $validated = $request->validate([
            'further_approver_id' => 'required|exists:users,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $furtherApprover = User::findOrFail($validated['further_approver_id']);
        $prevApproverId = $deliverable->approver_id;

        $deliverable->further_approver_id = $furtherApprover->id;
        $deliverable->approver_id = $furtherApprover->id;
        $deliverable->approval_stage = 'Further Approver';
        $deliverable->status = 'Approval Stage';
        $deliverable->save();

        // Audit log in approvals history
        $deliverable->approvalsHistory()->create([
            'user_id' => $user->id,
            'stage'   => 'Further Approver',
            'notes'   => !empty($validated['notes']) ? $validated['notes'] : "Sent to {$furtherApprover->name} for further approval.",
        ]);

        // Audit log in reassignments history
        DeliverableReassignment::create([
            'deliverable_id' => $deliverable->id,
            'role' => 'approver',
            'from_user_id' => $prevApproverId ?: $user->id,
            'to_user_id' => $furtherApprover->id,
            'reassigned_by_user_id' => $user->id,
            'reason' => !empty($validated['notes']) ? $validated['notes'] : 'Forwarded for further approval',
        ]);

        // Notification to Further Approver
        try {
            $furtherApprover->notify(new \App\Notifications\DeliverableUpdated(
                $deliverable,
                "forwarded **{$deliverable->title}** to you for further approval",
                'stage_update',
                $user
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Further approver notification error: ' . $e->getMessage());
        }

        // Broadcast real-time update
        try {
            \App\Events\DeliverablesUpdated::dispatch($deliverable->project_id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Broadcast error: ' . $e->getMessage());
        }

        return response()->json([
            'success' => true,
            'message' => "Deliverable sent to {$furtherApprover->name} for further approval.",
            'deliverable' => $deliverable->load(['writer', 'designer', 'brandManager', 'approver', 'coordinator', 'furtherApprover']),
            'assignee_name' => $deliverable->assignee_name ?: ($deliverable->writer?->name ?? ($deliverable->designer?->name ?? ($deliverable->coordinator?->name ?? 'Unassigned'))),
            'approver_id' => $deliverable->approver_id,
            'approver_name' => $deliverable->approver?->name,
            'further_approver_id' => $furtherApprover->id,
            'further_approver_name' => $furtherApprover->name,
            'approval_stage' => 'Further Approver',
            'status' => 'Approval Stage',
        ]);
    }

    /**
     * Update deliverable status via Kanban drag-and-drop or card action.
     * Enforces role-based flow: only assigned person can move to In Progress & submit to Approver;
     * once in Approval Stage, only the Approver can move it.
     */
    public function updateKanbanStatus(Request $request, Deliverable $deliverable)
    {
        $project = $deliverable->project;
        if (!$project || !in_array($project->workflow_type, ['campaign', 'pitch'])) {
            return response()->json(['success' => false, 'message' => 'Kanban status update is restricted to Campaign and Pitch projects.'], 403);
        }

        $validated = $request->validate([
            'status' => 'required|string|in:To Do,In Progress,Approval Stage,Done,Review,Approval',
            'approver_id' => 'nullable|exists:users,id',
            'revision_instructions' => 'nullable|string|max:1000',
        ]);

        $newStatus = $validated['status'];
        if (in_array($newStatus, ['Review', 'Approval'])) $newStatus = 'Approval Stage';

        $oldStatus = $deliverable->status ?? 'To Do';
        if (in_array($oldStatus, ['Review', 'Approval'])) $oldStatus = 'Approval Stage';

        $hasRevisionInstructions = !empty($validated['revision_instructions']);

        if ($oldStatus === $newStatus && !$hasRevisionInstructions) {
            return response()->json([
                'success' => true, 
                'status' => $newStatus, 
                'approval_stage' => $deliverable->approval_stage,
                'can_move' => true,
            ]);
        }

        $oldStatusLower = strtolower(trim($oldStatus));
        $newStatusLower = strtolower(trim($newStatus));

        // Workflow Rule 1: Deliverables in To Do can ONLY move to In Progress
        if (in_array($oldStatusLower, ['to do', 'todo']) && !in_array($newStatusLower, ['in progress', 'progress'])) {
            return response()->json([
                'success' => false,
                'message' => 'Deliverables in To Do can only be moved to In Progress.',
            ], 422);
        }

        // Workflow Rule 2: Deliverables cannot be moved back to To Do
        if (in_array($newStatusLower, ['to do', 'todo'])) {
            return response()->json([
                'success' => false,
                'message' => 'Deliverables cannot be moved back to To Do.',
            ], 422);
        }

        // Workflow Rule 3: Deliverables can ONLY move to Complete / Done from Approval Stage
        if (in_array($newStatusLower, ['done', 'completed', 'complete']) && !in_array($oldStatusLower, ['approval stage', 'approval', 'review', 'under review'])) {
            return response()->json([
                'success' => false,
                'message' => 'Deliverables in In Progress cannot be marked as complete directly. They must go through the Approval Stage first.',
            ], 422);
        }

        // Workflow Rule 4: Outline deliverables with coordinator must have a designer assigned before moving to In Progress
        $isOutline = $deliverable->isOutline();
        $isOutlineWithCoordinator = $isOutline && in_array($oldStatusLower, ['to do', 'todo']) && (empty($deliverable->designer_id) || $deliverable->approval_stage === 'Coordinator');
        if (in_array($newStatusLower, ['in progress', 'progress']) && $isOutlineWithCoordinator) {
            return response()->json([
                'success' => false,
                'require_designer' => true,
                'message' => 'Please assign a designer before moving this deliverable to In Progress.',
            ], 422);
        }

        $user = auth()->user();
        $isAdminOrManager = $user && (
            $user->isAdmin() || 
            in_array($user->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager']) ||
            $project->brand_manager_id == $user->id ||
            $project->approver_id == $user->id
        );

        // Assigned person check
        $assignedUserId = $deliverable->writer_id ?: ($deliverable->designer_id ?: ($deliverable->coordinator_id ?: null));
        $isAssigned = $assignedUserId && $user && $user->id == $assignedUserId;
        $isUnassigned = !$assignedUserId;

        // Approver check (including Further Approver)
        $approverId = $deliverable->approver_id ?: ($project->approver_id ?: null);
        $furtherApproverId = $deliverable->further_approver_id ?: null;
        $isDesignatedApprover = ($user && (
            ($approverId && (int)$user->id === (int)$approverId) ||
            ($furtherApproverId && (int)$user->id === (int)$furtherApproverId)
        ));

        $oldStatusLower = strtolower(trim($oldStatus));
        $isInApproval = in_array($oldStatusLower, ['approval stage', 'approval', 'review', 'under review']);
        $isCompleted = in_array($oldStatusLower, ['done', 'completed', 'complete']);

        // Flow authorization rules: Admins and Operations Managers can move anything anywhere
        if (!$isAdminOrManager) {
            if ($isInApproval) {
                // If it is currently in Approval Stage: ONLY the designated Approver can move it
                if (!$isDesignatedApprover) {
                    $approverName = $deliverable->approver?->name ?? 'the assigned approver';
                    return response()->json([
                        'success' => false,
                        'message' => "This deliverable is submitted for approval. Only the assigned approver ({$approverName}) can approve or return it.",
                    ], 403);
                }
            } elseif ($isCompleted) {
                // If currently Completed: ONLY Approver can move it
                if (!$isDesignatedApprover) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This deliverable is completed. Only an approver or admin can move it.',
                    ], 403);
                }
            } else {
                // Currently in To Do or In Progress:
                // 1. If unassigned: Cannot be moved until assigned
                if ($isUnassigned) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Please assign a team member before moving this deliverable.',
                    ], 403);
                }

                // 2. ONLY the assigned person can move it from To Do / In Progress!
                if (!$isAssigned) {
                    $assigneeName = $deliverable->assignee_name ?: ($deliverable->writer?->name ?? ($deliverable->designer?->name ?? ($deliverable->coordinator?->name ?? 'the assigned person')));
                    return response()->json([
                        'success' => false,
                        'message' => "Only the assigned person ({$assigneeName}) can move this deliverable.",
                    ], 403);
                }

                // 3. An assignee cannot jump straight to Complete without going through Approval Stage
                if ($newStatus === 'Done') {
                    return response()->json([
                        'success' => false,
                        'message' => 'Deliverables must be submitted to the Approval Stage for review before completing.',
                    ], 403);
                }
            }
        }

        // Apply state transition
        $isOutline = in_array(strtolower($deliverable->post_type ?? ''), ['outlines', 'outline']);

        if ($newStatus === 'Approval Stage') {
            // Require deliverable file/artwork before submitting to Approval Stage
            if (!$user->isAdmin() && !$deliverable->hasArtwork()) {
                return response()->json([
                    'success' => false,
                    'require_file' => true,
                    'message' => 'Please upload the deliverable file/artwork before submitting to the Approval Stage.',
                ], 422);
            }

            $approverIdToSet = !empty($validated['approver_id']) 
                ? (int)$validated['approver_id'] 
                : ($deliverable->approver_id ?: null);

            if (!$approverIdToSet) {
                return response()->json([
                    'success' => false,
                    'require_approver' => true,
                    'message' => 'Deliverables cannot move to the Approval Stage without an assigned approver. Please assign an approver.',
                ], 422);
            }

            $deliverable->approver_id = $approverIdToSet;
            $deliverable->status = 'Approval Stage';
            $deliverable->approval_stage = $isOutline ? 'Approver' : 'Approve';
            $deliverable->progress_percent = 60;
            $deliverable->save();

            // Mark any pending revisions as fixed/submitted to approval
            $deliverable->revisionsHistory()->whereNull('fixed_at')->update([
                'fixed_by_user_id' => $user->id,
                'fixed_at' => now(),
            ]);

            // Record audit log
            $deliverable->approvalsHistory()->create([
                'user_id' => $user->id,
                'stage'   => 'Approval Stage',
                'notes'   => 'Submitted to approver via Kanban board',
            ]);

            // Notify Approver
            $notifyApprover = $deliverable->approver ?? User::find($approverIdToSet);
            if ($notifyApprover && $notifyApprover->id !== $user->id) {
                try {
                    $notifyApprover->notify(new \App\Notifications\DeliverableUpdated(
                        $deliverable,
                        "submitted **{$deliverable->title}** for your approval",
                        'stage_update',
                        $user
                    ));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Kanban approval notification error: ' . $e->getMessage());
                }
            }
        } elseif ($newStatus === 'Done') {
            $deliverable->status = 'Done';
            $deliverable->approval_stage = 'Closed';
            $deliverable->progress_percent = 100;
            $deliverable->save();

            // Mark any pending revisions as fixed/submitted
            $deliverable->revisionsHistory()->whereNull('fixed_at')->update([
                'fixed_by_user_id' => $user->id,
                'fixed_at' => now(),
            ]);

            // Record audit log
            $deliverable->approvalsHistory()->create([
                'user_id' => $user->id,
                'stage'   => 'Approved',
                'notes'   => 'Approved and completed via Kanban board',
            ]);

            // Notify Worker
            $notifyWorker = $deliverable->writer ?? $deliverable->designer;
            if ($notifyWorker && $notifyWorker->id !== $user->id) {
                try {
                    $notifyWorker->notify(new \App\Notifications\DeliverableUpdated(
                        $deliverable,
                        "approved and completed **{$deliverable->title}**",
                        'stage_update',
                        $user
                    ));
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Kanban completion notification error: ' . $e->getMessage());
                }
            }
        } else {
            // Moving back to To Do or In Progress
            if ($isInApproval || $hasRevisionInstructions) {
                // Sent back from approval or requested changes for revisions/updates: ALWAYS route to 'In Progress'
                $newStatus = 'In Progress';
                $deliverable->status = 'In Progress';
                $deliverable->approval_stage = $isOutline ? 'Assignee' : 'Assign';
                $deliverable->progress_percent = 25;

                $instructions = !empty($validated['revision_instructions']) 
                    ? $validated['revision_instructions'] 
                    : ('Returned to In Progress for updates by approver via Kanban board');
                $deliverable->revisions = ($deliverable->revisions ?? 0) + 1;
                $deliverable->revision_instructions = $instructions;
                $deliverable->save();

                $deliverable->revisionsHistory()->create([
                    'user_id'           => $user->id,
                    'instructions'      => $instructions,
                    'stage_at_revision' => $oldStatus ?: 'Approval Stage',
                ]);

                // Notify Worker
                $notifyWorker = $deliverable->writer ?? $deliverable->designer;
                if ($notifyWorker && $notifyWorker->id !== $user->id) {
                    try {
                        $notifyWorker->notify(new \App\Notifications\DeliverableUpdated(
                            $deliverable,
                            "returned **{$deliverable->title}** to In Progress for updates" . (!empty($validated['revision_instructions']) ? ": \"{$instructions}\"" : ''),
                            'revision_request',
                            $user
                        ));
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('Kanban return notification error: ' . $e->getMessage());
                    }
                }
            } else {
                // Deliverables under revision cannot be moved back to 'To Do'
                if ($newStatus === 'To Do' && (($deliverable->revisions ?? 0) > 0 || !empty($deliverable->revision_instructions))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Deliverables under revision must remain in the In Progress column.',
                    ], 422);
                }

                $deliverable->status = $newStatus;
                $deliverable->approval_stage = $isOutline ? 'Assignee' : 'Assign';
                $deliverable->progress_percent = ($newStatus === 'In Progress') ? 25 : 0;
                $deliverable->save();
            }
        }

        // Real-time synchronization
        try {
            \App\Events\DeliverablesUpdated::dispatch($project->id);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('DeliverablesUpdated broadcast error: ' . $e->getMessage());
        }

        if ($deliverable->subtasks()->count() > 0) {
            $deliverable->subtasks()->update([
                'status' => $newStatus,
                'approval_stage' => $deliverable->approval_stage,
            ]);
        }

        // Recalculate if the current user can move it now in its new state
        $updatedAssignedId = $deliverable->writer_id ?: ($deliverable->designer_id ?: null);
        $updatedIsAssignee = $updatedAssignedId && $user && $user->id == $updatedAssignedId;
        $updatedApproverId = $deliverable->approver_id ?: ($project->approver_id ?: null);
        $updatedFurtherApproverId = $deliverable->further_approver_id ?: null;
        $updatedIsApprover = ($user && (
            ($updatedApproverId && (int)$user->id === (int)$updatedApproverId) ||
            ($updatedFurtherApproverId && (int)$user->id === (int)$updatedFurtherApproverId)
        ));

        if ($isAdminOrManager) {
            $canUserMoveNow = true;
        } elseif ($newStatus === 'Approval Stage' || $newStatus === 'Done') {
            $canUserMoveNow = $updatedIsApprover;
        } else {
            // In To Do or In Progress: only the assigned user can move it; if unassigned, false
            $canUserMoveNow = $updatedAssignedId ? $updatedIsAssignee : false;
        }

        $deliverable->load(['writer', 'designer', 'brandManager', 'approver', 'coordinator', 'furtherApprover', 'revisionsHistory.user', 'revisionsHistory.fixedByUser']);
        $deliverable->append(['revisions_history', 'approvals_history']);

        return response()->json([
            'success' => true,
            'message' => "Status updated to '{$newStatus}'.",
            'status' => $newStatus,
            'approval_stage' => $deliverable->approval_stage,
            'deliverable_id' => $deliverable->id,
            'assignee_name' => $deliverable->assignee_name,
            'approver_id' => $deliverable->approver_id,
            'approver_name' => $deliverable->approver?->name,
            'further_approver_id' => $deliverable->further_approver_id,
            'further_approver_name' => $deliverable->furtherApprover?->name,
            'has_file' => $deliverable->hasArtwork(),
            'can_move' => $canUserMoveNow,
            'revisions' => (int)($deliverable->revisions ?? 0),
            'revision_instructions' => $deliverable->revision_instructions,
            'deliverable' => $deliverable,
        ]);
    }

    /**
     * Authorize user access to a deliverable.
     */
    protected function authorizeDeliverableAccess(Deliverable $deliverable): void
    {
        $user = auth()->user();
        if (!$user) {
            abort(401);
        }
        if ($user->isAdmin() || $user->role === 'Operations Manager') {
            return;
        }

        $project = $deliverable->project;
        if (!$project) {
            return;
        }

        $brand = $project->brand;
        $hasBrandAccess = $brand && $brand->members()->where('users.id', $user->id)->exists();
        $hasProjectAccess = $project->members()->where('users.id', $user->id)->exists()
            || in_array($user->id, array_filter([
                $project->brand_manager_id, $project->lead_id, $project->writer_id,
                $project->designer_id, $project->approver_id, $project->coordinator_id, $project->created_by
            ]))
            || $project->deliverables()->where(function ($q) use ($user) {
                $q->where('writer_id', $user->id)
                  ->orWhere('designer_id', $user->id)
                  ->orWhere('approver_id', $user->id)
                  ->orWhere('brand_manager_id', $user->id)
                  ->orWhere('coordinator_id', $user->id)
                  ->orWhere('further_approver_id', $user->id);
            })->exists();

        $isAssignedToDeliverable = in_array($user->id, array_filter([
            $deliverable->writer_id,
            $deliverable->designer_id,
            $deliverable->approver_id,
            $deliverable->brand_manager_id,
            $deliverable->coordinator_id,
            $deliverable->further_approver_id,
            $deliverable->created_by ?? null,
        ]));

        if (!$hasBrandAccess && !$hasProjectAccess && !$isAssignedToDeliverable) {
            abort(403, 'Unauthorized access: You are not assigned to this deliverable, project, or brand.');
        }
    }

    /**
     * Verify that an external image URL is safe to retrieve (SSRF defense).
     */
    private function isSafeRemoteUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'])) {
            return false;
        }

        $host = $parts['host'];
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        if (!$ip || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        if ($ip === '169.254.169.254' || str_starts_with($ip, '127.') || str_starts_with($ip, '10.') || str_starts_with($ip, '192.168.')) {
            return false;
        }

        return true;
    }
}


