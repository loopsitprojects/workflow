@php
    $tasks = $project->deliverables->whereNull('parent_deliverable_id');
    $tasks->loadMissing(['revisionsHistory.user', 'revisionsHistory.fixedByUser', 'approvalsHistory.user']);

    $todoTasks = $tasks->filter(function($t) {
        $st = strtolower(trim($t->status ?? ''));
        return in_array($st, ['to do', 'to commence', 'not started', 'todo']) || empty($st);
    });

    $inProgressTasks = $tasks->filter(function($t) {
        $st = strtolower(trim($t->status ?? ''));
        return in_array($st, ['in progress', 'inprogress', 'on hold']);
    });

    $approvalTasks = $tasks->filter(function($t) {
        $st = strtolower(trim($t->status ?? ''));
        return in_array($st, ['approval stage', 'approval', 'review', 'under review', 'waiting for approval', 'waiting for feedback']);
    });

    $completeTasks = $tasks->filter(function($t) {
        $st = strtolower(trim($t->status ?? ''));
        return in_array($st, ['done', 'completed', 'complete']);
    });

    $brandMembers = $project->brand?->members ?? collect();
    $selectableUsers = $brandMembers
        ->merge($writers ?? collect())
        ->merge($designers ?? collect())
        ->merge($brandManagers ?? collect())
        ->merge($approvers ?? collect())
        ->merge($coordinators ?? collect())
        ->unique('id')
        ->values();

    if ($selectableUsers->isEmpty()) {
        $selectableUsers = \App\Models\User::orderBy('name')->get();
    }

    $subtaskTypes = \App\Models\SubtaskType::whereIn('workflow_type', [$project->workflow_type, 'all'])->orWhereNull('workflow_type')->get();
    if ($subtaskTypes->isEmpty()) {
        $subtaskTypes = \App\Models\SubtaskType::all();
    }
    if ($subtaskTypes->isEmpty()) {
        $subtaskTypes = collect([
            (object)['id' => 1, 'name' => 'Outlines'],
            (object)['id' => 2, 'name' => 'Static Post'],
            (object)['id' => 3, 'name' => 'Carousel'],
            (object)['id' => 4, 'name' => 'Reel'],
            (object)['id' => 5, 'name' => 'Presentation'],
            (object)['id' => 6, 'name' => 'Pitch Deck'],
        ]);
    }
    $currentKanbanUser = auth()->user();
    $currentKanbanUserId = auth()->id();
    $canManageDeliverables = $currentKanbanUser && (
        $currentKanbanUser->isAdmin() ||
        in_array($currentKanbanUser->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager', 'Approver', 'Approver Coordinator']) ||
        $project->lead_id == $currentKanbanUserId ||
        $project->brand_manager_id == $currentKanbanUserId ||
        $project->approver_id == $currentKanbanUserId
    );

    $brandManagersAndApprovers = \App\Models\User::whereIn('role', ['Brand Manager', 'Approver', 'Approver Coordinator', 'Operations Manager', 'Admin'])
        ->where(function ($q) use ($project) {
            if ($project->brand_id) {
                $q->whereHas('brands', fn($b) => $b->where('brands.id', $project->brand_id))
                  ->orWhereIn('role', ['Admin', 'Operations Manager', 'Brand Manager', 'Approver', 'Approver Coordinator']);
            }
        })
        ->orderBy('name')
        ->get();

    $selectableApprovers = $selectableUsers
        ->filter(fn($u) => in_array($u->role, ['Admin', 'Owner', 'Operations Manager', 'Brand Manager', 'Approver', 'Approver Coordinator']))
        ->merge($brandManagersAndApprovers)
        ->unique('id')
        ->sortBy(function($u) {
            return match($u->role) {
                'Brand Manager' => 1,
                'Approver' => 2,
                'Approver Coordinator' => 3,
                'Operations Manager' => 4,
                'Admin', 'Owner' => 5,
                default => 6,
            };
        })
        ->values();

    if ($selectableApprovers->isEmpty()) {
        $selectableApprovers = $selectableUsers;
    }
@endphp

<div class="campaign-kanban-wrapper" style="margin-bottom: 30px; overflow-x: auto; padding-bottom: 12px;">
    {{-- Kanban Board Grid --}}
    <div style="display: grid; grid-template-columns: repeat(4, minmax(280px, 1fr)); gap: 18px; align-items: start; min-width: 1160px;">
        
        {{-- ========================================================= --}}
        {{-- COLUMN 1: TO DO                                           --}}
        {{-- ========================================================= --}}
        <div class="kanban-column" 
             id="kanban-col-todo" 
             data-status="To Do"
             ondragover="kanbanOnDragOver(event)" 
             ondragleave="kanbanOnDragLeave(event)" 
             ondrop="kanbanOnDrop(event, 'To Do')"
             style="background: var(--bg-column); border: 1px solid var(--border-column); border-radius: 18px; padding: 16px; min-height: 480px; display: flex; flex-direction: column; gap: 12px; transition: all 0.2s ease;">
            
            {{-- Column Header --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 2px 4px 6px 4px;">
                <div style="display: inline-flex; align-items: center; gap: 8px;">
                    <div style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: var(--bg-card); border: 1px solid var(--border-card); color: var(--text-card-title); font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase;">
                        <span style="width: 6px; height: 6px; border-radius: 50%; background: #94a3b8;"></span>
                        <span>TO DO</span>
                    </div>
                    <span id="badge-count-todo" style="font-size: 12px; font-weight: 800; color: var(--text-card-sub);">{{ $todoTasks->count() }}</span>
                </div>
            </div>

            @if($canManageDeliverables)
            {{-- Inline Add Task Card for TO DO --}}
            <div id="inline-creator-todo" style="display: none;">
                @include('projects.partials.kanban_inline_creator', ['colStatus' => 'To Do'])
            </div>
            @endif

            {{-- Cards List --}}
            <div class="kanban-cards-list" id="cards-container-todo" style="display: flex; flex-direction: column; gap: 10px; min-height: 40px;">
                @foreach($todoTasks as $task)
                    @include('projects.partials.kanban_card', ['task' => $task])
                @endforeach
            </div>

            @if($canManageDeliverables)
            {{-- Add Task Button --}}
            <button type="button" 
                    id="btn-open-creator-todo"
                    onclick="openInlineCreator('todo')"
                    class="kanban-add-task-btn">
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                <span>Add Task</span>
            </button>
            @endif
        </div>

        {{-- ========================================================= --}}
        {{-- COLUMN 2: IN PROGRESS                                     --}}
        {{-- ========================================================= --}}
        <div class="kanban-column" 
             id="kanban-col-inprogress" 
             data-status="In Progress"
             ondragover="kanbanOnDragOver(event)" 
             ondragleave="kanbanOnDragLeave(event)" 
             ondrop="kanbanOnDrop(event, 'In Progress')"
             style="background: var(--bg-column); border: 1px solid var(--border-column); border-radius: 18px; padding: 16px; min-height: 480px; display: flex; flex-direction: column; gap: 12px; transition: all 0.2s ease;">
            
            {{-- Column Header --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 2px 4px 6px 4px;">
                <div style="display: inline-flex; align-items: center; gap: 8px;">
                    <div style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.25); color: #3b82f6; font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase;">
                        <span style="width: 6px; height: 6px; border-radius: 50%; background: #3b82f6;"></span>
                        <span>IN PROGRESS</span>
                    </div>
                    <span id="badge-count-inprogress" style="font-size: 12px; font-weight: 800; color: #3b82f6;">{{ $inProgressTasks->count() }}</span>
                </div>
            </div>

            @if($canManageDeliverables)
            {{-- Inline Add Task Card for IN PROGRESS --}}
            <div id="inline-creator-inprogress" style="display: none;">
                @include('projects.partials.kanban_inline_creator', ['colStatus' => 'In Progress'])
            </div>
            @endif

            {{-- Cards List --}}
            <div class="kanban-cards-list" id="cards-container-inprogress" style="display: flex; flex-direction: column; gap: 10px; min-height: 40px;">
                @foreach($inProgressTasks as $task)
                    @include('projects.partials.kanban_card', ['task' => $task])
                @endforeach
            </div>

            @if($canManageDeliverables)
            {{-- Add Task Button --}}
            <button type="button" 
                    id="btn-open-creator-inprogress"
                    onclick="openInlineCreator('inprogress')"
                    class="kanban-add-task-btn">
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                <span>Add Task</span>
            </button>
            @endif
        </div>

        {{-- ========================================================= --}}
        {{-- COLUMN 3: APPROVAL STAGE                                  --}}
        {{-- ========================================================= --}}
        <div class="kanban-column" 
             id="kanban-col-approval" 
             data-status="Approval Stage"
             ondragover="kanbanOnDragOver(event)" 
             ondragleave="kanbanOnDragLeave(event)" 
             ondrop="kanbanOnDrop(event, 'Approval Stage')"
             style="background: var(--bg-column); border: 1px solid var(--border-column); border-radius: 18px; padding: 16px; min-height: 480px; display: flex; flex-direction: column; gap: 12px; transition: all 0.2s ease;">
            
            {{-- Column Header --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 2px 4px 6px 4px;">
                <div style="display: inline-flex; align-items: center; gap: 8px;">
                    <div style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: rgba(245, 158, 11, 0.1); border: 1px solid rgba(245, 158, 11, 0.25); color: #f59e0b; font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase;">
                        <span style="width: 6px; height: 6px; border-radius: 50%; background: #f59e0b;"></span>
                        <span>APPROVAL STAGE</span>
                    </div>
                    <span id="badge-count-approval" style="font-size: 12px; font-weight: 800; color: #f59e0b;">{{ $approvalTasks->count() }}</span>
                </div>
            </div>

            @if($canManageDeliverables)
            {{-- Inline Add Task Card for APPROVAL STAGE --}}
            <div id="inline-creator-approval" style="display: none;">
                @include('projects.partials.kanban_inline_creator', ['colStatus' => 'Approval Stage'])
            </div>
            @endif

            {{-- Cards List --}}
            <div class="kanban-cards-list" id="cards-container-approval" style="display: flex; flex-direction: column; gap: 10px; min-height: 40px;">
                @foreach($approvalTasks as $task)
                    @include('projects.partials.kanban_card', ['task' => $task])
                @endforeach
            </div>

            @if($canManageDeliverables)
            {{-- Add Task Button --}}
            <button type="button" 
                    id="btn-open-creator-approval"
                    onclick="openInlineCreator('approval')"
                    class="kanban-add-task-btn">
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                <span>Add Task</span>
            </button>
            @endif
        </div>

        {{-- ========================================================= --}}
        {{-- COLUMN 4: COMPLETE                                        --}}
        {{-- ========================================================= --}}
        <div class="kanban-column" 
             id="kanban-col-complete" 
             data-status="Done"
             ondragover="kanbanOnDragOver(event)" 
             ondragleave="kanbanOnDragLeave(event)" 
             ondrop="kanbanOnDrop(event, 'Done')"
             style="background: var(--bg-column); border: 1px solid var(--border-column); border-radius: 18px; padding: 16px; min-height: 480px; display: flex; flex-direction: column; gap: 12px; transition: all 0.2s ease;">
            
            {{-- Column Header --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 2px 4px 6px 4px;">
                <div style="display: inline-flex; align-items: center; gap: 8px;">
                    <div style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 9999px; background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.25); color: #10b981; font-size: 11px; font-weight: 800; letter-spacing: 0.05em; text-transform: uppercase;">
                        <span style="width: 6px; height: 6px; border-radius: 50%; background: #10b981;"></span>
                        <span>COMPLETE</span>
                    </div>
                    <span id="badge-count-complete" style="font-size: 12px; font-weight: 800; color: #10b981;">{{ $completeTasks->count() }}</span>
                </div>
            </div>

            @if($canManageDeliverables)
            {{-- Inline Add Task Card for COMPLETE --}}
            <div id="inline-creator-complete" style="display: none;">
                @include('projects.partials.kanban_inline_creator', ['colStatus' => 'Done'])
            </div>
            @endif

            {{-- Cards List --}}
            <div class="kanban-cards-list" id="cards-container-complete" style="display: flex; flex-direction: column; gap: 10px; min-height: 40px;">
                @foreach($completeTasks as $task)
                    @include('projects.partials.kanban_card', ['task' => $task])
                @endforeach
            </div>

            @if($canManageDeliverables)
            {{-- Add Task Button --}}
            <button type="button" 
                    id="btn-open-creator-complete"
                    onclick="openInlineCreator('complete')"
                    class="kanban-add-task-btn">
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                <span>Add Task</span>
            </button>
            @endif
        </div>

    </div>
</div>

{{-- Kanban Drag & Drop and Quick Creator JavaScript --}}
<script>
let draggedTaskId = null;
let draggedCardElement = null;
let currentlyEditingCardId = null;
let justOpenedCardId = null;
let justOpenedInlineCreator = null;
let isDraggingKanbanCard = false;
let pendingApproverAction = null;
let pendingRevisionAction = null;

const kanbanSelectableUsers = @json($selectableUsers->map(fn($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role]));
const kanbanSelectableApprovers = @json($selectableApprovers->map(fn($u) => ['id' => $u->id, 'name' => $u->name, 'role' => $u->role]));
const kanbanSubtaskTypes = @json($subtaskTypes->map(fn($st) => ['name' => $st->name]));
const kanbanCurrentUserId = {{ auth()->id() ?? 'null' }};
const kanbanCurrentUserRole = "{{ auth()->user()?->role ?? '' }}";
const kanbanIsAdmin = {{ (auth()->user() && auth()->user()->isAdmin()) ? 'true' : 'false' }};
const kanbanIsAdminOrManager = {{ (auth()->user() && (auth()->user()->isAdmin() || in_array(auth()->user()->role, ['Admin', 'Owner', 'Operations Manager']))) ? 'true' : 'false' }};
const kanbanCanManageDeliverables = {{ $canManageDeliverables ? 'true' : 'false' }};
const kanbanProjectApproverId = {{ $project->approver_id ?? ($project->brand_manager_id ?? ($project->lead_id ?? 'null')) }};
const kanbanProjectExplicitApproverId = {{ $project->approver_id ?? 'null' }};
const kanbanProjectBrandManagerId = {{ $project->brand_manager_id ?? 'null' }};
const kanbanProjectCoordinatorId = {{ $project->coordinator_id ?? 'null' }};
const kanbanProjectName = @json($project->name ?? 'Campaign Project');

function canUserReassignDeliverable(taskOrId) {
    if (kanbanIsAdmin) return true;
    const role = (kanbanCurrentUserRole || '').toLowerCase().trim();
    if (['admin', 'owner', 'operations manager', 'brand manager', 'approver', 'approver coordinator'].includes(role)) {
        return true;
    }
    const currentUserId = Number(kanbanCurrentUserId);
    if (!currentUserId) return false;
    const task = (taskOrId && typeof taskOrId === 'object') ? taskOrId : (campaignDeliverablesData[taskOrId] || null);
    if (task && task.approver_id && Number(task.approver_id) === currentUserId) return true;
    if (kanbanProjectExplicitApproverId && Number(kanbanProjectExplicitApproverId) === currentUserId) return true;
    if (kanbanProjectBrandManagerId && Number(kanbanProjectBrandManagerId) === currentUserId) return true;

    // Check if task is outline and current user is coordinator
    const postType = (task?.post_type || '').toLowerCase().trim();
    const isOutline = (postType === 'outlines' || postType === 'outline');
    if (isOutline && task) {
        if (task.coordinator_id && Number(task.coordinator_id) === currentUserId) return true;
        if (kanbanProjectCoordinatorId && Number(kanbanProjectCoordinatorId) === currentUserId) return true;
        if (role === 'coordinator') return true;
    }
    return false;
}

const campaignDeliverablesData = {};
@foreach($tasks as $t)
@php
    $dlRaw = null;
    $dlFmt = null;
    if (!empty($t->deadline)) {
        try {
            $parsed = \Carbon\Carbon::parse($t->deadline);
            $dlRaw = $parsed->format('Y-m-d');
            $dlFmt = $parsed->format('d M, Y');
        } catch (\Throwable $e) {
            $dlRaw = (string)$t->deadline;
            $dlFmt = (string)$t->deadline;
        }
    }
    $createdFmt = null;
    if (!empty($t->created_at)) {
        try {
            $createdFmt = \Carbon\Carbon::parse($t->created_at)->format('d M, Y');
        } catch (\Throwable $e) {
            $createdFmt = (string)$t->created_at;
        }
    }
    $tRevsList = $t->revisionsHistory->map(function($r, $idx) use ($t) {
        $fixedAtFormatted = null;
        $fixedByName = $r->fixedByUser?->name ?? null;
        if (!empty($r->fixed_at)) {
            try {
                $fixedAtFormatted = \Carbon\Carbon::parse($r->fixed_at)->format('d M, Y h:i A');
            } catch (\Throwable $e) {
                $fixedAtFormatted = (string)$r->fixed_at;
            }
        } else {
            // Check if there is an approval submission recorded after this revision was created
            $matchingApproval = $t->approvalsHistory
                ->filter(function($a) use ($r) {
                    return $r->created_at && $a->created_at && $a->created_at >= $r->created_at;
                })
                ->sortBy('created_at')
                ->first();
            if ($matchingApproval) {
                $fixedAtFormatted = $matchingApproval->created_at ? $matchingApproval->created_at->format('d M, Y h:i A') : null;
                if (!$fixedByName) {
                    $fixedByName = $matchingApproval->user?->name;
                }
            } elseif (in_array(strtolower($t->status ?? ''), ['approval stage', 'approval', 'review', 'done', 'completed', 'complete'])) {
                $fixedAtFormatted = $t->updated_at ? $t->updated_at->format('d M, Y h:i A') : null;
                if (!$fixedByName) {
                    $fixedByName = $t->writer?->name ?? $t->assignee_name;
                }
            }
        }

        return [
            'round' => (int)($r->round ?? ($t->revisionsHistory->count() - $idx)),
            'user_name' => $r->user?->name ?? 'Approver',
            'instructions' => $r->instructions,
            'stage' => $r->stage_at_revision ?? 'Approval Stage',
            'image_path' => $r->image_path ? asset('storage/' . $r->image_path) : null,
            'revision_deadline' => $r->revision_deadline ? \Carbon\Carbon::parse($r->revision_deadline)->format('d M, Y') : null,
            'date' => $r->created_at ? $r->created_at->format('d M, Y h:i A') : '',
            'created_at' => $r->created_at?->toISOString(),
            'fixed_at' => $fixedAtFormatted,
            'fixed_by_user_name' => $fixedByName,
        ];
    })->values();

    $tApprovalsList = $t->approvalsHistory->map(function($a) {
        return [
            'user_name' => $a->user?->name ?? 'Team Member',
            'stage' => $a->stage,
            'notes' => $a->notes,
            'date' => $a->created_at ? $a->created_at->format('d M, Y h:i A') : '',
            'created_at' => $a->created_at?->toISOString(),
        ];
    })->values();

    $tReassignmentsList = $t->reassignments->map(function($re) {
        return [
            'id' => $re->id,
            'role' => $re->role,
            'from_user_name' => $re->fromUser?->name ?? 'Unassigned',
            'to_user_name' => $re->toUser?->name ?? 'Unknown',
            'reassigned_by_name' => $re->reassignedBy?->name ?? 'Manager',
            'reason' => $re->reason,
            'date' => $re->created_at ? $re->created_at->format('d M, Y h:i A') : '',
            'created_at' => $re->created_at?->toISOString(),
        ];
    })->values();

    $tFurtherApproverUser = $t->furtherApprover ?: ($t->further_approver_id ? \App\Models\User::find($t->further_approver_id) : null);
    $tApproverUser = $t->approver ?: ($project->approver ?: null);
    if ($tFurtherApproverUser && $tApproverUser && $tApproverUser->id === $tFurtherApproverUser->id) {
        $prevReassign = $t->reassignmentsHistory()->where('role', 'approver')->latest()->first();
        if ($prevReassign && $prevReassign->from_user_id && $prevReassign->from_user_id !== $tFurtherApproverUser->id) {
            $origUser = \App\Models\User::find($prevReassign->from_user_id);
            if ($origUser) $tApproverUser = $origUser;
        } elseif ($project->approver && $project->approver_id !== $tFurtherApproverUser->id) {
            $tApproverUser = $project->approver;
        }
    }
@endphp
campaignDeliverablesData[{{ $t->id }}] = {
    id: {{ $t->id }},
    title: @json($t->title),
    post_type: @json($t->post_type ?? 'Outlines'),
    status: @json($t->status ?? 'To Do'),
    priority: @json($t->priority ?? 'Medium'),
    deadline: @json($dlRaw),
    deadline_formatted: @json($dlFmt),
    concept: @json($t->concept ?? ''),
    caption: @json($t->caption ?? ''),
    post_copy: @json($t->post_copy ?? ($t->subtask_copy ?? '')),
    notes: @json($t->notes ?? ''),
    description: @json($t->description ?? ''),
    reference_files_list: @json($t->getReferenceFilesArray()),
    reference_urls_list: @json($t->getReferenceUrlsArray()),
    final_designs_list: @json($t->getFinalDesignsArray()),
    final_designs_urls_list: @json($t->getFinalDesignsUrlsArray()),
    has_artwork: {{ $t->hasArtwork() ? 'true' : 'false' }},
    writer_id: {{ $t->writer_id ?? 'null' }},
    designer_id: {{ $t->designer_id ?? 'null' }},
    coordinator_id: {{ $t->coordinator_id ?? 'null' }},
    coordinator_name: @json($t->coordinator?->name ?? ($project->coordinator?->name ?? null)),
    designer_name: @json($t->designer?->name ?? null),
    designer_deadline: @json($t->designer_deadline ? $t->designer_deadline->toISOString() : null),
    designer_deadline_formatted: @json($t->designer_deadline ? \Carbon\Carbon::parse($t->designer_deadline)->format('d M, Y') : null),
    approval_stage: @json($t->approval_stage ?? ''),
    further_approver_id: {{ $tFurtherApproverUser?->id ?? 'null' }},
    further_approver_name: @json($tFurtherApproverUser?->name ?? null),
    approver_id: {{ $tApproverUser?->id ?? ($t->approver_id ?? 'null') }},
    created_by: {{ $t->created_by ?? ($t->effective_creator_id ?? 'null') }},
    assignee_name: @json($t->assignee_name ?: ($t->writer?->name ?? ($t->designer?->name ?? ($t->coordinator?->name ?? 'Unassigned')))),
    approver_name: @json($tApproverUser?->name ?? ($project->approver?->name ?? null)),
    created_at_formatted: @json($createdFmt),
    revisions: {{ (int)($t->revisions ?? 0) }},
    revision_instructions: @json($t->revision_instructions ?? ''),
    revision_deadline: @json($t->revision_deadline ? \Carbon\Carbon::parse($t->revision_deadline)->format('d M, Y') : null),
    revisions_history: @json($tRevsList),
    approvals_history: @json($tApprovalsList),
    reassignments_history: @json($tReassignmentsList)
};
@endforeach

function isAssignStageName(val) {
    const s = (val || '').toLowerCase().trim();
    return !s || s === 'assign' || s === 'assignee' || s === 'todo' || s === 'to do' || s === 'in progress' || s === 'writer' || s === 'coordinator';
}

function checkCardMovePermission(d) {
    const pType = (d.post_type || '').toLowerCase().trim();
    const isOutline = (pType === 'outlines' || pType === 'outline');
    const needsDesigner = isOutline && (!d.designer_id || d.approval_stage === 'Coordinator');

    if (needsDesigner) {
        return { canMove: false, reason: 'Please assign a designer before moving this deliverable to In Progress.' };
    }

    if (kanbanIsAdminOrManager) {
        return { canMove: true, reason: '' };
    }
    const status = (d.status || 'To Do').trim();
    const statusLower = status.toLowerCase();
    const isInApproval = ['approval stage', 'approval', 'review', 'under review'].includes(statusLower);
    const isDone = ['done', 'completed', 'complete'].includes(statusLower);

    const assignedId = d.writer_id || d.designer_id || null;
    const isAssigned = (assignedId && kanbanCurrentUserId == assignedId);
    const isUnassigned = !assignedId;

    const approverId = d.approver_id || kanbanProjectApproverId;
    const isApprover = (approverId && kanbanCurrentUserId == approverId);

    if (isInApproval) {
        if (isApprover) {
            return { canMove: true, reason: '' };
        }
        const approverName = d.approver_name || 'the assigned approver';
        return { canMove: false, reason: `Submitted to ${approverName}. Only that approver can approve or return this deliverable.` };
    }

    if (isDone) {
        if (isApprover) {
            return { canMove: true, reason: '' };
        }
        return { canMove: false, reason: 'This deliverable is completed. Only an approver or admin can move it.' };
    }

    // In To Do or In Progress:
    if (isUnassigned) {
        return { canMove: false, reason: 'Please assign a team member before moving this deliverable.' };
    }

    if (isAssigned) {
        return { canMove: true, reason: '' };
    }

    const assigneeName = d.assignee_name || 'the assigned person';
    return { canMove: false, reason: `Only the assigned person (${assigneeName}) can move this deliverable.` };
}

function isCardEditorOpen(taskId) {
    return currentlyEditingCardId === taskId;
}

function handleCardClick(taskId) {
    if (isDraggingKanbanCard) return;
    if (currentlyEditingCardId === taskId) return;
    toggleCardEditor(taskId, true);
}

function toggleCardEditor(taskId, open) {
    const card = document.getElementById('kanban-card-' + taskId);
    const view = document.getElementById('kanban-card-view-' + taskId);
    const editor = document.getElementById('kanban-card-editor-' + taskId);
    if (!card || !view || !editor) return;

    if (open) {
        // Close any other open editor
        if (currentlyEditingCardId && currentlyEditingCardId !== taskId) {
            toggleCardEditor(currentlyEditingCardId, false);
        }
        currentlyEditingCardId = taskId;
        justOpenedCardId = taskId;
        setTimeout(() => {
            if (justOpenedCardId === taskId) justOpenedCardId = null;
        }, 100);

        card.setAttribute('draggable', 'false');
        card.style.border = '1.5px solid #64748b';
        card.style.boxShadow = '0 6px 18px rgba(0,0,0,0.08)';
        card.style.cursor = 'default';
        view.style.display = 'none';
        editor.style.display = 'block';

        const titleInput = document.getElementById('card-input-title-' + taskId);
        if (titleInput) {
            setTimeout(() => {
                titleInput.focus();
                titleInput.select();
            }, 50);
        }
    } else {
        if (currentlyEditingCardId === taskId) {
            currentlyEditingCardId = null;
        }
        const canMove = card.getAttribute('data-can-move') !== 'false';
        card.setAttribute('draggable', canMove ? 'true' : 'false');
        // Restore border based on status
        const status = card.getAttribute('data-status') || 'To Do';
        let statusBorderColor = 'var(--color-border-primary)';
        if (['Done', 'Completed', 'Complete'].includes(status)) statusBorderColor = '#10b981';
        else if (['Approval Stage', 'Approval', 'Review', 'Under Review'].includes(status)) statusBorderColor = '#f59e0b';
        else if (['In Progress', 'on hold'].includes(status)) statusBorderColor = '#6366f1';
        card.style.border = '1px solid var(--color-border-primary)';
        card.style.borderLeft = '3px solid ' + statusBorderColor;
        card.style.boxShadow = '0 1px 4px rgba(0,0,0,0.03)';
        card.style.cursor = canMove ? 'grab' : 'pointer';
        editor.style.display = 'none';
        view.style.display = 'block';
    }
}

function handleCardAssigneeChange(taskId) {
    const sel = document.getElementById('card-input-writer-' + taskId);
    const reasonRow = document.getElementById('card-reassign-reason-row-' + taskId);
    if (!sel) return;

    // Synchronize editor header badge immediately with selected assignee
    const editorBadge = document.getElementById('card-editor-assignee-badge-' + taskId);
    if (editorBadge) {
        const selectedOption = sel.options[sel.selectedIndex];
        const hasAssignee = Boolean(sel.value);
        let name = 'Unassigned';
        if (hasAssignee && selectedOption) {
            name = selectedOption.text.split('(')[0].trim();
        }
        const span = editorBadge.querySelector('span') || editorBadge;
        span.textContent = name;
        if (hasAssignee) {
            editorBadge.classList.add('is-assigned');
            editorBadge.classList.remove('is-unassigned');
            editorBadge.style.color = 'var(--badge-blue-text, #93c5fd)';
            editorBadge.style.background = 'var(--badge-blue-bg, rgba(59,130,246,0.18))';
            editorBadge.style.border = 'var(--badge-blue-border, 1px solid rgba(147,197,253,0.35))';
            editorBadge.title = 'Assigned to ' + name;
        } else {
            editorBadge.classList.remove('is-assigned');
            editorBadge.classList.add('is-unassigned');
            editorBadge.style.color = 'var(--text-card-sub)';
            editorBadge.style.background = 'var(--bg-column)';
            editorBadge.style.border = '1px solid var(--border-card)';
            editorBadge.title = 'No assignee';
        }
    }

    if (!reasonRow) return;
    const orig = sel.getAttribute('data-original-writer-id');
    if (orig && sel.value && String(sel.value) !== String(orig)) {
        reasonRow.style.display = 'flex';
        const reasonInput = document.getElementById('card-input-reassign-reason-' + taskId);
        if (reasonInput) reasonInput.focus();
    } else {
        reasonRow.style.display = 'none';
    }
}

function handleCardApproverChange(taskId) {
    const sel = document.getElementById('card-input-approver-' + taskId);
    const card = document.getElementById('kanban-card-' + taskId);
    if (!sel) return;

    const stLower = (card ? card.getAttribute('data-status') : '') || (campaignDeliverablesData[taskId]?.status) || '';
    const isInApproval = ['approval stage', 'approval', 'review', 'under review'].includes(stLower.toLowerCase().trim());
    if (!isInApproval) return;

    const selectedOption = sel.options[sel.selectedIndex];
    const hasApprover = Boolean(sel.value);
    let name = 'Approver';
    if (hasApprover && selectedOption) {
        name = selectedOption.text.split('(')[0].trim();
    }

    const editorBadge = document.getElementById('card-editor-assignee-badge-' + taskId);
    if (editorBadge) {
        const span = editorBadge.querySelector('span') || editorBadge;
        span.textContent = name;
        if (hasApprover) {
            editorBadge.classList.add('is-assigned');
            editorBadge.classList.remove('is-unassigned');
            editorBadge.style.color = 'var(--badge-blue-text, #93c5fd)';
            editorBadge.style.background = 'var(--badge-blue-bg, rgba(59,130,246,0.18))';
            editorBadge.style.border = 'var(--badge-blue-border, 1px solid rgba(147,197,253,0.35))';
            editorBadge.title = 'Assigned to ' + name + ' (Approver)';
        }
    }
}

async function submitInlineCardEdit(event, taskId) {
    event.preventDefault();
    const card = document.getElementById('kanban-card-' + taskId);
    const editor = document.getElementById('kanban-card-editor-' + taskId);
    if (!card || !editor) return;

    const titleInput = document.getElementById('card-input-title-' + taskId);
    const postTypeSelect = document.getElementById('card-input-post-type-' + taskId);
    const writerSelect = document.getElementById('card-input-writer-' + taskId);
    const deadlineInput = document.getElementById('card-input-deadline-' + taskId);
    const prioritySelect = document.getElementById('card-input-priority-' + taskId);

    const title = titleInput ? titleInput.value.trim() : '';
    if (!title) {
        alert('Please enter a task name.');
        if (titleInput) titleInput.focus();
        return;
    }

    const postType = postTypeSelect ? postTypeSelect.value : '';
    const writerId = writerSelect && writerSelect.value ? writerSelect.value : '';
    const origWriterId = writerSelect ? writerSelect.getAttribute('data-original-writer-id') : '';
    const reasonRow = document.getElementById('card-reassign-reason-row-' + taskId);
    const reasonInput = document.getElementById('card-input-reassign-reason-' + taskId);
    let reassignReason = reasonInput ? reasonInput.value.trim() : '';

    if (origWriterId && writerId && String(writerId) !== String(origWriterId) && !reassignReason) {
        reassignReason = prompt('Please enter a reason for reassigning this deliverable:') || '';
    }

    const approverSelect = document.getElementById('card-input-approver-' + taskId);
    const approverId = approverSelect && approverSelect.value ? approverSelect.value : '';
    const deadline = deadlineInput && deadlineInput.value ? deadlineInput.value : '';
    const priority = prioritySelect ? prioritySelect.value : 'Medium';

    const saveBtn = document.getElementById('card-btn-save-' + taskId);
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<span>Saving…</span>';
    }

    try {
        const response = await fetch(`/deliverables/${taskId}/campaign-kanban/quick-update`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
            body: JSON.stringify({
                title: title,
                post_type: postType,
                writer_id: writerId,
                approver_id: approverId,
                deadline: deadline,
                priority: priority,
                reassignment_reason: reassignReason,
            })
        });

        const result = await response.json();
        if (response.ok && result.success && result.deliverable) {
            const d = result.deliverable;
            if (writerSelect) {
                writerSelect.setAttribute('data-original-writer-id', d.writer_id || '');
            }
            if (reasonRow) reasonRow.style.display = 'none';
            if (reasonInput) reasonInput.value = '';
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].assignee_name = d.assignee_name || d.writer?.name || 'Unassigned';
                campaignDeliverablesData[taskId].writer_id = d.writer_id;
                if (reassignReason) {
                    if (!Array.isArray(campaignDeliverablesData[taskId].reassignments_history)) {
                        campaignDeliverablesData[taskId].reassignments_history = [];
                    }
                    campaignDeliverablesData[taskId].reassignments_history.unshift({
                        id: Date.now(),
                        role: 'writer',
                        from_user_name: 'Previous',
                        to_user_name: d.assignee_name || 'Assigned',
                        reassigned_by_name: 'You',
                        reason: reassignReason,
                        date: 'Just now',
                        created_at: new Date().toISOString()
                    });
                }
            }
            updateCardViewElements(taskId, d);
            toggleCardEditor(taskId, false);
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Deliverable updated', type: 'success' } }));
        } else {
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Failed to update deliverable.', type: 'error' } }));
        }
    } catch (err) {
        console.error('Error updating card inline:', err);
        alert('Network error while updating deliverable.');
    } finally {
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<span>Save</span><span style="font-size:11px; opacity:0.7;">↵</span>';
        }
    }
}

function updateCardViewElements(taskId, d) {
    d = Object.assign({}, campaignDeliverablesData[taskId] || {}, d || {});
    const card = document.getElementById('kanban-card-' + taskId);
    if (card) {
        if (d.approver_id) card.setAttribute('data-approver-id', d.approver_id);
        if (d.approver_name) card.setAttribute('data-approver-name', d.approver_name);
        const perm = checkCardMovePermission(d);
        card.setAttribute('data-can-move', perm.canMove ? 'true' : 'false');
        card.setAttribute('data-restriction-reason', perm.reason);
        card.setAttribute('draggable', perm.canMove ? 'true' : 'false');
        card.style.cursor = perm.canMove ? 'grab' : 'pointer';
        card.title = perm.reason;
    }

    const titleEl = document.getElementById('card-view-title-' + taskId);
    if (titleEl && d.title) titleEl.textContent = d.title;

    const postTypeEl = document.getElementById('card-view-post-type-' + taskId);
    if (postTypeEl && d.post_type) postTypeEl.textContent = d.post_type;

    const pType = (d.post_type || '').toLowerCase().trim();
    const isOutline = (pType === 'outlines' || pType === 'outline');
    const stLower = (d.status || (card ? card.getAttribute('data-status') : '') || '').toLowerCase().trim();
    const isInApproval = ['approval stage', 'approval', 'review', 'under review'].includes(stLower);
    const isCompleted = ['done', 'completed', 'complete'].includes(stLower);
    const isFurtherApproverStage = (d.approval_stage === 'Further Approver');
    const approverRoleTitle = isFurtherApproverStage ? 'Further Approver' : 'Approver';

    const authorName = d.assignee_name || d.writer_name || (card ? card.getAttribute('data-assignee-name') : '') || 'Unassigned';
    const approverName = d.approver_name || (card ? card.getAttribute('data-approver-name') : null) || 'Approver';
    const furtherApproverName = d.further_approver_name || (card ? card.getAttribute('data-further-approver-name') : null) || '';

    let name = 'Unassigned';
    let hasAssignee = false;
    let needsDesigner = false;

    if (isInApproval || isCompleted) {
        const activeReviewerName = (isFurtherApproverStage && furtherApproverName) ? furtherApproverName : approverName;
        name = activeReviewerName;
        hasAssignee = Boolean(d.approver_id || d.further_approver_id || (activeReviewerName && activeReviewerName !== 'Unassigned' && activeReviewerName !== 'Approver' && activeReviewerName !== 'Further Approver'));
    } else if (isOutline) {
        needsDesigner = (!d.designer_id || d.approval_stage === 'Coordinator');
        hasAssignee = !needsDesigner && Boolean(d.designer_id || (authorName && authorName !== 'Unassigned'));
        name = needsDesigner ? 'Assign Designer' : (hasAssignee ? (d.designer_name ? 'Des: ' + d.designer_name : authorName) : 'Unassigned');
    } else {
        hasAssignee = Boolean(authorName && authorName !== 'Unassigned');
        name = hasAssignee ? authorName : 'Unassigned';
    }

    const avatarEl = document.getElementById('card-view-avatar-' + taskId);
    const initial = (name && name !== 'Unassigned' && name !== 'Assign Designer') ? name.trim().charAt(0).toUpperCase() : 'U';
    if (avatarEl) {
        avatarEl.textContent = initial;
        avatarEl.title = (name && name !== 'Unassigned') ? ((isInApproval || isCompleted) ? (approverRoleTitle + ': ' + name) : ('Assigned to ' + name)) : 'Unassigned';
    }

    const dateContainer = document.getElementById('card-view-date-' + taskId);
    if (dateContainer) {
        if (d.deadline) {
            try {
                const dt = new Date(d.deadline);
                const formatted = dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
                dateContainer.style.display = 'inline-flex';
                const span = dateContainer.querySelector('span');
                if (span) span.textContent = formatted;
            } catch(e) {
                dateContainer.style.display = 'inline-flex';
                const span = dateContainer.querySelector('span');
                if (span) span.textContent = d.deadline;
            }
        } else {
            dateContainer.style.display = 'none';
        }
    }

    let desDateContainer = document.getElementById('card-view-des-date-' + taskId);
    if (d.designer_deadline) {
        try {
            const dt = new Date(d.designer_deadline);
            const formatted = dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
            if (!desDateContainer) {
                const footerMeta = card ? (card.querySelector('.kanban-card-view > div:last-child > div:first-child') || dateContainer?.parentElement) : dateContainer?.parentElement;
                if (footerMeta) {
                    desDateContainer = document.createElement('div');
                    desDateContainer.id = 'card-view-des-date-' + taskId;
                    desDateContainer.style.cssText = 'display: inline-flex; align-items: center; gap: 3px; font-size: 10px; font-weight: 800; color: #ec4899; background: rgba(236, 72, 153, 0.1); border: 1px solid rgba(236, 72, 153, 0.25); padding: 1px 5px; border-radius: 4px;';
                    desDateContainer.innerHTML = `<svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg><span>Des: ${formatted}</span>`;
                    footerMeta.appendChild(desDateContainer);
                }
            } else {
                desDateContainer.style.display = 'inline-flex';
                const span = desDateContainer.querySelector('span');
                if (span) span.textContent = 'Des: ' + formatted;
            }
        } catch(e) {}
    } else if (desDateContainer) {
        desDateContainer.style.display = 'none';
    }

    const prioFlag = document.getElementById('card-view-prio-' + taskId);
    if (prioFlag) {
        const prioColor = (d.priority === 'High Priority' || d.priority === 'Urgent' || d.priority === 'High') ? '#ef4444' : (d.priority === 'Low' ? '#64748b' : '#10b981');
        prioFlag.setAttribute('fill', prioColor);
        prioFlag.title = d.priority || 'Medium';
    }

    ['card-view-assignee-badge-', 'card-editor-assignee-badge-', 'card-readonly-assignee-badge-'].forEach(prefix => {
        const badge = document.getElementById(prefix + taskId);
        if (badge) {
            badge.classList.remove('is-assigned', 'is-unassigned', 'is-needs-designer');
            if (needsDesigner) {
                badge.classList.add('is-needs-designer');
                badge.innerHTML = `<svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg><span>Assign Designer</span>`;
                badge.style.color = '';
                badge.style.background = '';
                badge.style.border = '';
                badge.title = 'Click to assign a designer';
            } else if (hasAssignee) {
                badge.classList.add('is-assigned');
                badge.innerHTML = `<span>${escapeHtml(name)}</span>`;
                badge.style.color = 'var(--badge-blue-text, #93c5fd)';
                badge.style.background = 'var(--badge-blue-bg, rgba(59,130,246,0.18))';
                badge.style.border = 'var(--badge-blue-border, 1px solid rgba(147,197,253,0.35))';
                badge.title = (isInApproval || isCompleted) ? (approverRoleTitle + ': ' + name) : ('Assigned to ' + name);
            } else {
                badge.classList.add('is-unassigned');
                badge.innerHTML = `<span>Unassigned</span>`;
                badge.style.color = 'var(--color-text-secondary)';
                badge.style.background = 'var(--color-bg-secondary)';
                badge.style.border = '1px solid var(--color-border-primary)';
                badge.title = 'No assignee';
            }
        }
    });

    if (card) {
        card.setAttribute('data-needs-designer', needsDesigner ? '1' : '0');
        if (needsDesigner) {
            card.setAttribute('data-can-move', 'false');
            card.setAttribute('draggable', 'false');
            card.setAttribute('data-restriction-reason', 'Please assign a designer before moving this deliverable to In Progress.');
            card.title = 'Please assign a designer before moving this deliverable to In Progress.';
        }
    }

    const readonlyAssigneeName = document.getElementById('card-readonly-assignee-name-' + taskId);
    if (readonlyAssigneeName) {
        readonlyAssigneeName.textContent = authorName;
    }

    const approverLabelEl = document.getElementById('card-view-approver-label-' + taskId);
    if (approverLabelEl) {
        approverLabelEl.textContent = 'Approver';
    }

    const resolvedApproverName = d.approver_name || approverName;
    const approverNameEl = document.getElementById('card-view-approver-name-' + taskId);
    if (approverNameEl && (resolvedApproverName || d.approver_id)) {
        approverNameEl.textContent = resolvedApproverName;
        approverNameEl.style.color = (resolvedApproverName && resolvedApproverName !== 'Unassigned') ? 'var(--color-text-primary)' : 'var(--color-text-secondary)';
    }

    // Further Approver row
    const furtherApproverRow = document.getElementById('card-view-further-approver-row-' + taskId);
    const furtherApproverNameEl = document.getElementById('card-view-further-approver-name-' + taskId);
    const resolvedFurtherApproverName = d.further_approver_name || furtherApproverName;
    const hasFurtherApprover = Boolean(resolvedFurtherApproverName || d.further_approver_id);
    const isNowToDo = ['to do', 'todo', 'backlog', 'new', ''].includes(stLower);

    if (furtherApproverRow) {
        furtherApproverRow.style.display = (!isNowToDo && hasFurtherApprover) ? 'flex' : 'none';
    }
    if (furtherApproverNameEl && resolvedFurtherApproverName) {
        furtherApproverNameEl.textContent = resolvedFurtherApproverName;
    }

    const stageBadge = document.getElementById('card-view-stage-' + taskId);
    if (stageBadge) {
        const stg = d.approval_stage || d.stage || '';
        if (isAssignStageName(stg)) {
            stageBadge.style.display = 'none';
        } else if (stg) {
            stageBadge.textContent = stg;
            stageBadge.style.display = 'inline-flex';
        }
    }

    if (typeof d.revisions !== 'undefined' || typeof d.revision_instructions !== 'undefined') {
        const revCount = d.revisions || 0;
        const revMsg = d.revision_instructions || '';
        const hasRevs = (revCount > 0 || Boolean(revMsg));

        const vBadge = document.getElementById('card-view-revision-badge-' + taskId);
        const vNum = document.getElementById('card-view-revision-num-' + taskId);
        if (vBadge) {
            vBadge.style.display = hasRevs ? 'inline-flex' : 'none';
            vBadge.title = revMsg ? ('Revision alert: ' + revMsg) : ('Revision Round ' + (revCount || 1));
        }
        if (vNum) vNum.textContent = revCount || 1;

        const eBadge = document.getElementById('card-editor-revision-badge-' + taskId);
        const eNum = document.getElementById('card-editor-revision-num-' + taskId);
        if (eBadge) eBadge.style.display = hasRevs ? 'inline-flex' : 'none';
        if (eNum) eNum.textContent = revCount || 1;

        const eBox = document.getElementById('card-editor-revision-box-' + taskId);
        const eText = document.getElementById('card-editor-revision-text-' + taskId);
        const eBoxNum = document.getElementById('card-editor-revision-box-num-' + taskId);
        if (eBox) eBox.style.display = revMsg ? 'block' : 'none';
        if (eText) eText.textContent = revMsg;
        if (eBoxNum) eBoxNum.textContent = 'Round ' + (revCount || 1);

        const roBadge = document.getElementById('card-readonly-revision-badge-' + taskId);
        const roNum = document.getElementById('card-readonly-revision-num-' + taskId);
        if (roBadge) roBadge.style.display = hasRevs ? 'inline-flex' : 'none';
        if (roNum) roNum.textContent = revCount || 1;

        const roBox = document.getElementById('card-readonly-revision-box-' + taskId);
        const roText = document.getElementById('card-readonly-revision-text-' + taskId);
        const roBoxNum = document.getElementById('card-readonly-revision-box-num-' + taskId);
        if (roBox) roBox.style.display = revMsg ? 'block' : 'none';
        if (roText) roText.textContent = revMsg;
        if (roBoxNum) roBoxNum.textContent = 'Round ' + (revCount || 1);

        const roRow = document.getElementById('card-readonly-revisions-row-' + taskId);
        const roTotal = document.getElementById('card-readonly-revisions-total-' + taskId);
        if (roRow) roRow.style.display = hasRevs ? 'flex' : 'none';
        if (roTotal) roTotal.textContent = revCount || 1;
    }
}

async function quickUploadCardFile(event, taskId) {
    const input = event.target;
    if (!input || !input.files || input.files.length === 0) return;

    const files = Array.from(input.files);
    const card = document.getElementById('kanban-card-' + taskId);
    
    // Find all upload labels on this card (view badge, read-only badge, or "Add" button)
    const labels = [
        document.getElementById('card-upload-label-' + taskId),
        document.getElementById('card-view-upload-label-' + taskId),
        ...(card ? Array.from(card.querySelectorAll('.card-add-file-label-' + taskId)) : [])
    ].filter(Boolean);

    const origLabels = labels.map(l => ({ el: l, html: l.innerHTML }));
    labels.forEach(l => {
        l.innerHTML = `<span style="display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:700;color:#2563eb;"><svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation:spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" style="opacity:0.25;"></circle><path fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" style="opacity:0.75;"></path></svg> Uploading…</span>`;
    });

    const fd = new FormData();
    fd.append('action', 'save_only');
    files.forEach(f => fd.append('final_designs_files[]', f));
    if (files.length === 1) fd.append('final_designs_file', files[0]);

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    const fileNames = files.map(f => f.name).join(', ');

    if (window.showHighlightedUpload) {
        window.showHighlightedUpload({
            title: 'Uploading Deliverable Work…',
            filename: fileNames,
            type: 'artwork',
            percent: 15,
            status: 'Uploading file to server…'
        });
    }

    const restoreLabels = () => {
        origLabels.forEach(item => { item.el.innerHTML = item.html; });
    };

    try {
        const data = await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', `/deliverables/${taskId}/submit`);
            xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken || '');
            xhr.setRequestHeader('Accept', 'application/json');

            xhr.upload.onprogress = function(e) {
                if (e.lengthComputable && window.updateHighlightedUpload) {
                    const pct = Math.round((e.loaded / e.total) * 92);
                    window.updateHighlightedUpload(pct, `Uploading ${files.length > 1 ? files.length + ' files' : ''} (${pct}%)…`);
                }
            };

            xhr.onload = function() {
                try {
                    const res = JSON.parse(xhr.responseText || '{}');
                    if (xhr.status >= 200 && xhr.status < 300 && res.success) {
                        if (window.updateHighlightedUpload) {
                            window.updateHighlightedUpload(100, 'Processing upload…');
                        }
                        setTimeout(() => {
                            if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                            resolve(res);
                        }, 250);
                    } else {
                        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                        reject(new Error(res.message || 'Upload failed with status ' + xhr.status));
                    }
                } catch(e) {
                    if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                    reject(e);
                }
            };

            xhr.onerror = function() {
                if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                reject(new Error('Network error uploading file.'));
            };

            xhr.send(fd);
        });

        if (card) {
            card.setAttribute('data-has-file', 'true');
        }
        if (window.projectDeliverables && window.projectDeliverables[taskId]) {
            window.projectDeliverables[taskId] = data.deliverable || window.projectDeliverables[taskId];
        }
        if (campaignDeliverablesData[taskId] && data.deliverable) {
            campaignDeliverablesData[taskId].final_designs_list = data.deliverable.final_designs_list || [];
            campaignDeliverablesData[taskId].final_designs_urls_list = data.deliverable.final_designs_urls_list || [];
            campaignDeliverablesData[taskId].has_artwork = true;
            const modal = document.getElementById('campaignDetailsModalOverlay');
            if (modal && modal.style.display !== 'none' && String(modal.dataset.currentTaskId) === String(taskId)) {
                renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
            }
        }
        window.dispatchEvent(new CustomEvent('toast', { detail: { message: 'Deliverable file(s) uploaded successfully!', type: 'success' } }));
        updateCardArtworkUI(taskId, data.deliverable);
    } catch (err) {
        console.error('Quick file upload error:', err);
        restoreLabels();
        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
        window.dispatchEvent(new CustomEvent('toast', { detail: { message: err.message || 'Failed to upload file.', type: 'error' } }));
    } finally {
        input.value = '';
    }
}

async function quickRemoveDeliverableFile(taskId, fileIndex) {
    const confirmed = await window.customConfirm({
        title: 'Remove Uploaded Work?',
        message: 'Are you sure you want to remove this uploaded work file?',
        confirmText: 'Remove',
        isDanger: true,
        type: 'danger'
    });
    if (!confirmed) return;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    try {
        const res = await fetch(`/deliverables/${taskId}/submit`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken || ''
            },
            body: JSON.stringify({
                delete_final_designs_file_index: fileIndex
            })
        });
        const data = await res.json();
        if (data.success && data.deliverable) {
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: 'File removed successfully', type: 'success' } }));
            if (window.projectDeliverables && window.projectDeliverables[taskId]) {
                window.projectDeliverables[taskId] = data.deliverable;
            }
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].final_designs_list = data.deliverable.final_designs_list || [];
                campaignDeliverablesData[taskId].final_designs_urls_list = data.deliverable.final_designs_urls_list || [];
                campaignDeliverablesData[taskId].has_artwork = Boolean(data.deliverable.has_artwork || (data.deliverable.final_designs_list && data.deliverable.final_designs_list.length > 0));
                const modal = document.getElementById('campaignDetailsModalOverlay');
                if (modal && modal.style.display !== 'none' && String(modal.dataset.currentTaskId) === String(taskId)) {
                    renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
                }
            }
            updateCardArtworkUI(taskId, data.deliverable);
        } else {
            alert(data.message || 'Failed to remove file.');
        }
    } catch (err) {
        console.error('Error removing file:', err);
        alert('Network error while removing file.');
    }
}

function previewDeliverableArtwork(elOrUrl, filename, downloadUrl) {
    let fUrl = '';
    let fName = '';
    let dUrl = '';

    if (typeof elOrUrl === 'object' && elOrUrl !== null) {
        fUrl = elOrUrl.dataset.fileUrl || elOrUrl.getAttribute('data-file-url') || '';
        fName = elOrUrl.dataset.filename || elOrUrl.getAttribute('data-filename') || '';
        dUrl = elOrUrl.dataset.downloadUrl || elOrUrl.getAttribute('data-download-url') || '';
    } else {
        fUrl = elOrUrl || '';
        fName = filename || '';
        dUrl = downloadUrl || '';
    }

    if (!fUrl) return;

    const modal = document.getElementById('artworkPreviewModal');
    if (!modal) return;

    const titleEl = document.getElementById('artworkPreviewTitle');
    if (titleEl) titleEl.textContent = fName || 'Deliverable File Preview';

    const ext = (fName.split('.').pop() || '').toLowerCase();
    const metaEl = document.getElementById('artworkPreviewMeta');
    if (metaEl) {
        metaEl.textContent = ext ? `${ext.toUpperCase()} File` : 'Uploaded Deliverable Work';
    }

    const dlBtn = document.getElementById('artworkPreviewDownloadBtn');
    if (dlBtn) {
        dlBtn.href = dUrl || fUrl;
        dlBtn.setAttribute('download', fName || 'download');
    }

    const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);
    const isPdf = ext === 'pdf';
    const isVideo = ['mp4', 'webm', 'ogg', 'mov'].includes(ext);

    const body = document.getElementById('artworkPreviewContent');
    if (body) {
        if (isImg) {
            body.innerHTML = `
                <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; width: 100%; max-height: 75vh;">
                    <img src="${escapeHtml(fUrl)}" alt="${escapeHtml(fName)}" style="max-height: 72vh; max-width: 100%; object-fit: contain; border-radius: 8px; box-shadow: 0 4px 20px rgba(0,0,0,0.18);">
                </div>
            `;
        } else if (isPdf) {
            body.innerHTML = `
                <div style="width: 100%; height: 75vh; border-radius: 8px; overflow: hidden; background: #525659;">
                    <iframe src="${escapeHtml(fUrl)}" style="width: 100%; height: 100%; border: none;"></iframe>
                </div>
            `;
        } else if (isVideo) {
            body.innerHTML = `
                <div style="display: flex; justify-content: center; align-items: center; width: 100%; max-height: 75vh; background: #000; border-radius: 8px; overflow: hidden;">
                    <video src="${escapeHtml(fUrl)}" controls autoplay style="max-height: 72vh; max-width: 100%;"></video>
                </div>
            `;
        } else {
            body.innerHTML = `
                <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 48px 24px; text-align: center; background: var(--color-bg-secondary); border-radius: 12px; border: 1.5px dashed var(--color-border-primary); max-width: 440px; margin: auto;">
                    <div style="width: 64px; height: 64px; border-radius: 16px; background: rgba(59,130,246,0.12); color: #2563eb; display: flex; align-items: center; justify-content: center; margin-bottom: 16px;">
                        <svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <h4 style="margin: 0 0 6px 0; font-size: 15px; font-weight: 700; color: var(--color-text-primary); word-break: break-all;">${escapeHtml(fName)}</h4>
                    <p style="margin: 0 0 20px 0; font-size: 12.5px; color: var(--color-text-secondary); line-height: 1.4;">This file type cannot be previewed directly in the browser. Click below to download and view on your device.</p>
                    <a href="${escapeHtml(dUrl || fUrl)}" download style="display: inline-flex; align-items: center; gap: 8px; padding: 10px 22px; border-radius: 8px; background: #10b981; color: #ffffff; font-size: 13px; font-weight: 700; text-decoration: none; box-shadow: 0 2px 8px rgba(16,185,129,0.35);">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                        <span>Download File</span>
                    </a>
                </div>
            `;
        }
    }

    modal.style.display = 'flex';
}

function closeArtworkPreviewModal() {
    const modal = document.getElementById('artworkPreviewModal');
    if (modal) {
        modal.style.display = 'none';
        const body = document.getElementById('artworkPreviewContent');
        if (body) body.innerHTML = '';
    }
}

function updateCardArtworkUI(taskId, d) {
    const card = document.getElementById('kanban-card-' + taskId);
    if (!card) return;

    let files = d.final_designs_list || [];
    if (!Array.isArray(files)) {
        files = files ? [files] : [];
    }
    const hasFiles = files.length > 0;
    card.setAttribute('data-has-file', hasFiles ? 'true' : 'false');

    const canUpload = card.getAttribute('data-can-manage') === 'true' || kanbanIsAdmin || (d.writer_id && kanbanCurrentUserId == d.writer_id);
    const status = card.getAttribute('data-status') || '';
    const isToDo = (status === 'To Do');

    // Update compact Work badge on the outside card face
    const workBadge = document.getElementById('card-view-work-badge-' + taskId);
    const workCount = document.getElementById('card-view-work-count-' + taskId);
    if (workBadge) {
        if (hasFiles) {
            workBadge.style.display = 'inline-flex';
            if (workCount) workCount.textContent = files.length;
            workBadge.title = `${files.length} deliverable file(s) uploaded`;
        } else {
            workBadge.style.display = 'none';
        }
    }

    const editor = document.getElementById('kanban-card-editor-' + taskId);
    const editorUploadBox = document.getElementById('card-upload-box-' + taskId);
    const viewUploadBox = document.getElementById('card-view-upload-box-' + taskId);

    // If both exist in a read-only container (no form), clean up any rogue duplicate
    if (editor && !editor.querySelector('form') && editorUploadBox && viewUploadBox) {
        editorUploadBox.remove();
    }

    const uploadBox = (editor && !editor.querySelector('form')) 
        ? (viewUploadBox || editorUploadBox)
        : (editorUploadBox || viewUploadBox);

    if (!uploadBox) return;

    if (hasFiles) {
        let itemsHtml = '';
        files.forEach((fUrl, idx) => {
            const cleanUrl = fUrl.split('?')[0];
            const rawFilename = cleanUrl.substring(cleanUrl.lastIndexOf('/') + 1);
            let filename = decodeURIComponent(rawFilename);
            if (!filename) filename = 'File ' + (idx + 1);
            const ext = filename.split('.').pop().toLowerCase();
            const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);

            const iconHtml = isImg
                ? `<img src="${fUrl}" alt="" style="width: 18px; height: 18px; border-radius: 3px; object-fit: cover; flex-shrink: 0; border: 1px solid var(--color-border-primary);">`
                : `<div style="width: 18px; height: 18px; border-radius: 3px; background: rgba(59,130,246,0.12); color: #2563eb; display: flex; align-items: center; justify-content: center; flex-shrink: 0;"><svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg></div>`;

            const downloadUrl = `/deliverables/${taskId}/download-artwork/${idx}`;

            itemsHtml += `
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 4px 6px; border-radius: 6px; background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary);">
                    <div style="display: flex; align-items: center; gap: 5px; min-width: 0; flex: 1; cursor: pointer;" 
                         data-file-url="${escapeHtml(fUrl)}" 
                         data-filename="${escapeHtml(filename)}" 
                         data-download-url="${escapeHtml(downloadUrl)}" 
                         onclick="event.stopPropagation(); previewDeliverableArtwork(this);" 
                         title="Click to view file">
                        ${iconHtml}
                        <span style="font-size: 11px; font-weight: 600; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(filename)}">${escapeHtml(filename)}</span>
                    </div>
                    <div style="display: inline-flex; align-items: center; gap: 4px; flex-shrink: 0;">
                        <button type="button" 
                                data-file-url="${escapeHtml(fUrl)}" 
                                data-filename="${escapeHtml(filename)}" 
                                data-download-url="${escapeHtml(downloadUrl)}" 
                                onclick="event.stopPropagation(); previewDeliverableArtwork(this);" 
                                style="font-size: 10px; font-weight: 700; color: #3b82f6; border: none; cursor: pointer; padding: 2px 7px; border-radius: 4px; background: rgba(59,130,246,0.1); line-height: 1.4;" 
                                title="View in popup">View</button>
                        ${canUpload ? `<button type="button" onclick="event.stopPropagation(); quickRemoveDeliverableFile(${taskId}, ${idx})" style="background: transparent; border: none; cursor: pointer; color: #ef4444; font-size: 11px; font-weight: 800; padding: 1px 3px; border-radius: 3px; line-height: 1;" title="Remove this file">✕</button>` : ''}
                    </div>
                </div>
            `;
        });

        uploadBox.innerHTML = `
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                <span style="font-size: 10.5px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 4px;">
                    <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <span>Uploaded Work (${files.length})</span>
                </span>
                ${(canUpload && !isToDo) ? `
                <label class="card-add-file-label card-add-file-label-${taskId}" style="cursor: pointer; font-size: 10.5px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 2px;" title="Upload additional file or image" onclick="event.stopPropagation()">
                    <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                    <span>Add</span>
                    <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${taskId})">
                </label>
                ` : ''}
            </div>
            <div id="card-files-list-${taskId}" style="display: flex; flex-direction: column; gap: 4px;">
                ${itemsHtml}
            </div>
        `;
        uploadBox.style.display = 'block';
    } else {
        if (isToDo) {
            uploadBox.style.display = 'none';
        } else {
            uploadBox.style.display = 'block';
            if (canUpload) {
                uploadBox.innerHTML = `
                    <label style="display: flex; align-items: center; justify-content: center; gap: 6px; width: 100%; padding: 7px 10px; border-radius: 8px; background: rgba(16, 185, 129, 0.1); border: 1.5px dashed rgba(16, 185, 129, 0.45); color: #10b981; font-size: 11.5px; font-weight: 700; cursor: pointer; transition: all 0.15s ease; box-sizing: border-box;" 
                           onmouseover="this.style.background='rgba(16, 185, 129, 0.2)'; this.style.borderColor='#10b981';" 
                           onmouseout="this.style.background='rgba(16, 185, 129, 0.1)'; this.style.borderColor='rgba(16, 185, 129, 0.45)';"
                           onclick="event.stopPropagation()">
                        <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.3"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                        <span id="card-upload-label-${taskId}">Upload Work (Image or File)</span>
                        <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${taskId})">
                    </label>
                `;
            } else {
                uploadBox.innerHTML = `
                    <div style="font-size: 10.5px; font-weight: 600; color: var(--color-text-secondary); text-align: center;">
                        Waiting for assignee to upload deliverable work
                    </div>
                `;
            }
        }
    }

    if (viewUploadBox && viewUploadBox !== uploadBox) {
        viewUploadBox.innerHTML = uploadBox.innerHTML;
        viewUploadBox.style.display = uploadBox.style.display;
    }
    if (editorUploadBox && editorUploadBox !== uploadBox) {
        editorUploadBox.innerHTML = uploadBox.innerHTML;
        editorUploadBox.style.display = uploadBox.style.display;
    }
}

function kanbanOnDragStart(event, taskId) {
    if (currentlyEditingCardId === taskId) {
        event.preventDefault();
        return;
    }
    const card = document.getElementById('kanban-card-' + taskId);
    if (card && card.getAttribute('data-can-move') === 'false') {
        event.preventDefault();
        const reason = card.getAttribute('data-restriction-reason') || 'You do not have permission to move this card.';
        window.dispatchEvent(new CustomEvent('toast', { detail: { message: reason, type: 'warning' } }));
        return;
    }
    isDraggingKanbanCard = true;
    draggedTaskId = taskId;
    draggedCardElement = event.currentTarget;
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', taskId);
    setTimeout(() => {
        if (draggedCardElement) draggedCardElement.style.opacity = '0.45';
    }, 0);
}

function kanbanOnDragEnd(event) {
    setTimeout(() => { isDraggingKanbanCard = false; }, 100);
    if (draggedCardElement) {
        draggedCardElement.style.opacity = '1';
    }
    draggedTaskId = null;
    draggedCardElement = null;
    document.querySelectorAll('.kanban-column').forEach(col => {
        col.style.boxShadow = 'none';
        col.style.transform = 'none';
    });
}

function kanbanOnDragOver(event) {
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    const col = event.currentTarget;
    col.style.boxShadow = '0 0 0 2px #3b82f6 inset';
}

function kanbanOnDragLeave(event) {
    const col = event.currentTarget;
    col.style.boxShadow = 'none';
}

async function kanbanOnDrop(event, targetStatus) {
    event.preventDefault();
    const col = event.currentTarget;
    col.style.boxShadow = 'none';

    const taskId = event.dataTransfer.getData('text/plain') || draggedTaskId;
    if (!taskId) return;

    const card = document.getElementById('kanban-card-' + taskId);
    if (!card) return;

    const oldStatus = card.getAttribute('data-status');
    if (oldStatus === targetStatus) return;

    const normOld = (oldStatus || '').toLowerCase().trim();
    const normTarget = (targetStatus || '').toLowerCase().trim();
    const isFromToDo = ['to do', 'todo'].includes(normOld);
    const isToProgress = ['in progress', 'progress'].includes(normTarget);
    const isTargetToDo = ['to do', 'todo'].includes(normTarget);
    const isFromProgress = ['in progress', 'progress'].includes(normOld);
    const isOldApproval = ['approval stage', 'approval', 'review', 'under review'].includes(normOld);

    // Flow Rule 1: Deliverables in To Do can ONLY move to In Progress
    if (isFromToDo && !isToProgress) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables in To Do can only be moved to In Progress.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 1b: Outline deliverable with coordinator cannot move to In Progress until designer is assigned
    const cardNeedsDesigner = card ? (card.getAttribute('data-needs-designer') === '1') : false;
    if (isToProgress && cardNeedsDesigner) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Please assign a designer before moving this deliverable to In Progress.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 2: Deliverables cannot be moved back to To Do
    if (isTargetToDo) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables cannot be moved back to To Do.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 3: Deliverables can ONLY move to Complete / Done from Approval Stage
    const isTargetDone = ['done', 'completed', 'complete'].includes(normTarget);
    if (isTargetDone && !isOldApproval) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables in In Progress cannot be marked as complete directly. They must go through the Approval Stage first.', type: 'error' } 
        }));
        return;
    }

    // Check if target is Approval Stage
    const isTargetApproval = ['Approval Stage', 'Approval', 'Review'].includes(targetStatus);
    const currentApproverId = card ? card.getAttribute('data-approver-id') : null;
    const hasApprover = Boolean(currentApproverId && currentApproverId !== 'null' && currentApproverId !== '0' && currentApproverId.trim() !== '');
    const hasFile = card ? (card.getAttribute('data-has-file') === 'true') : false;

    if (isTargetApproval) {
        if (!hasFile && !kanbanIsAdmin) {
            openUploadDeliverableModal(taskId, targetStatus, oldStatus, card);
            return;
        }
        openAssignApproverModal(taskId, targetStatus, oldStatus, card);
        return;
    }

    // Check if moving out of Approval Stage back for revisions: Always route to In Progress!
    if (isOldApproval) {
        if (targetStatus === 'To Do' || targetStatus === 'In Progress') {
            openRevisionPromptModal(taskId, 'In Progress', oldStatus, card);
            return;
        }
    }

    // Deliverables that already have revisions must remain in In Progress
    const revBadge = card.querySelector('#card-view-revision-badge-' + taskId);
    const hasRevs = (revBadge && revBadge.style.display !== 'none') 
        || parseInt(card.querySelector('#card-view-revision-num-' + taskId)?.textContent || '0', 10) > 0;
    if (hasRevs && targetStatus === 'To Do') {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables with revisions must remain in the In Progress column.', type: 'error' } 
        }));
        return;
    }

    // Ask confirmation before moving to a different column
    const taskTitle = card.querySelector('#card-view-title-' + taskId)?.textContent?.trim()
        || card.querySelector('[data-card-title]')?.textContent?.trim() 
        || card.querySelector('h4')?.textContent?.trim() 
        || 'this deliverable';

    const displayTarget = (targetStatus === 'Done') ? 'Completed' : targetStatus;
    const displayOld = (oldStatus === 'Done') ? 'Completed' : oldStatus;

    let confirmTitle = 'Move Deliverable?';
    let confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>${displayTarget}</strong>?`;
    let confirmBtnText = `Yes, Move`;
    let confirmType = 'info';

    if (targetStatus === 'Done') {
        confirmTitle = 'Complete Deliverable?';
        confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>Completed</strong> and mark it as done?`;
        confirmBtnText = 'Yes, Complete';
        confirmType = 'success';
    } else if (targetStatus === 'Approval Stage') {
        confirmTitle = 'Submit to Approval?';
        confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>Approval Stage</strong>?`;
        confirmBtnText = 'Yes, Submit';
        confirmType = 'info';
    } else if (targetStatus === 'In Progress') {
        confirmTitle = 'Move to In Progress?';
        confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>In Progress</strong>?`;
        confirmBtnText = 'Yes, Move';
        confirmType = 'info';
    } else if (targetStatus === 'To Do') {
        confirmTitle = 'Move to To Do?';
        confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> back to <strong>To Do</strong>?`;
        confirmBtnText = 'Yes, Move';
        confirmType = 'info';
    }

    let confirmed = false;
    if (typeof window.customConfirm === 'function') {
        confirmed = await window.customConfirm({
            title: confirmTitle,
            message: confirmMessage,
            confirmText: confirmBtnText,
            cancelText: 'Cancel',
            isDanger: false,
            type: confirmType
        });
    } else {
        confirmed = window.confirm(`Are you sure you want to move "${taskTitle}" from ${displayOld} to ${displayTarget}?`);
    }

    if (!confirmed) {
        return;
    }

    executeKanbanMove(taskId, targetStatus, oldStatus, card, { approver_id: currentApproverId });
}

async function executeKanbanMove(taskId, targetStatus, oldStatus, card, extraData = {}) {
    if (!card) {
        card = document.getElementById('kanban-card-' + taskId);
    }

    const isClosing = (targetStatus === 'Done');
    if (isClosing && typeof window.showDeliverableClosingOverlay === 'function') {
        const taskTitle = (card && card.querySelector('#card-view-title-' + taskId)?.textContent?.trim())
            || (campaignDeliverablesData[taskId]?.title)
            || 'Deliverable';
        window.showDeliverableClosingOverlay({
            title: 'Closing Deliverable…',
            subtitle: `Completing and closing "${taskTitle}"…`,
            status: 'Updating status…'
        });
    }

    // Target container
    let containerId = 'cards-container-todo';
    if (targetStatus === 'In Progress') containerId = 'cards-container-inprogress';
    else if (targetStatus === 'Approval Stage' || targetStatus === 'Approval' || targetStatus === 'Review') containerId = 'cards-container-approval';
    else if (targetStatus === 'Done') containerId = 'cards-container-complete';

    const targetContainer = document.getElementById(containerId);
    if (!targetContainer && !card) return;

    // Optimistically move card in DOM if present
    const oldContainer = card ? card.parentElement : null;
    if (card && targetContainer) {
        targetContainer.appendChild(card);
        card.setAttribute('data-status', targetStatus);

        if (campaignDeliverablesData[taskId]) {
            campaignDeliverablesData[taskId].status = targetStatus;
            if (extraData && extraData.approver_id) {
                campaignDeliverablesData[taskId].approver_id = extraData.approver_id;
            }
            if (extraData && extraData.approver_name) {
                campaignDeliverablesData[taskId].approver_name = extraData.approver_name;
            }
        }
        updateCardViewElements(taskId, campaignDeliverablesData[taskId] || { status: targetStatus, id: taskId });

        // Toggle approver visibility: hidden in To Do stage, shown in next stages
        const isNowToDo = (targetStatus === 'To Do');
        const approverRow = document.getElementById('card-view-approver-row-' + taskId);
        if (approverRow) {
            approverRow.style.display = isNowToDo ? 'none' : 'flex';
        }
        const furtherApproverRow = document.getElementById('card-view-further-approver-row-' + taskId);
        if (furtherApproverRow) {
            const hasFurther = Boolean(campaignDeliverablesData[taskId]?.further_approver_name || campaignDeliverablesData[taskId]?.further_approver_id);
            furtherApproverRow.style.display = (!isNowToDo && hasFurther) ? 'flex' : 'none';
        }
        const approverEditorRow = document.getElementById('card-editor-approver-row-' + taskId);
        if (approverEditorRow) {
            approverEditorRow.style.display = isNowToDo ? 'none' : 'flex';
        }
        const furtherApproverEditorRow = document.getElementById('card-editor-further-approver-row-' + taskId);
        if (furtherApproverEditorRow) {
            const hasFurther = Boolean(campaignDeliverablesData[taskId]?.further_approver_name || campaignDeliverablesData[taskId]?.further_approver_id);
            furtherApproverEditorRow.style.display = (!isNowToDo && hasFurther) ? 'flex' : 'none';
        }

        // Toggle upload work visibility: hidden in To Do stage, visible once moved to In Progress or later
        const hasFiles = card.getAttribute('data-has-file') === 'true';
        const uploadBoxes = card.querySelectorAll('.card-upload-box-' + taskId + ', #card-upload-box-' + taskId + ', #card-view-upload-box-' + taskId);
        uploadBoxes.forEach(ub => {
            if (isNowToDo && !hasFiles) {
                ub.style.display = 'none';
            } else {
                ub.style.display = 'block';
            }
        });
        const addFileLabels = card.querySelectorAll('.card-add-file-label-' + taskId);
        addFileLabels.forEach(lbl => {
            lbl.style.display = isNowToDo ? 'none' : 'inline-flex';
        });

        // Update status border accent
        updateCardStatusUI(card, targetStatus);
        recalculateKanbanCounts();
    }

    // Call API to persist
    try {
        const payload = Object.assign({ status: targetStatus }, extraData);
        const response = await fetch('/deliverables/' + taskId + '/update-kanban-status', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
            body: JSON.stringify(payload)
        });

        const result = await response.json();
        if (!response.ok || !result.success) {
            if (isClosing && typeof window.hideDeliverableClosingOverlay === 'function') {
                window.hideDeliverableClosingOverlay();
            }
            // Revert on failure
            if (card && oldContainer) {
                oldContainer.appendChild(card);
                card.setAttribute('data-status', oldStatus);
                if (campaignDeliverablesData[taskId]) {
                    campaignDeliverablesData[taskId].status = oldStatus;
                }
                updateCardViewElements(taskId, campaignDeliverablesData[taskId] || { status: oldStatus, id: taskId });
                updateCardStatusUI(card, oldStatus);
                recalculateKanbanCounts();
            }
            if (result.require_approver) {
                openAssignApproverModal(taskId, targetStatus, oldStatus, card);
            }
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Failed to update status.', type: 'error' } }));
            return result;
        } else {
            // Update stage badge and permission on card
            if (card) {
                if (result.approval_stage !== undefined) {
                    const stageBadge = document.getElementById('card-view-stage-' + taskId);
                    if (stageBadge) {
                        if (isAssignStageName(result.approval_stage)) {
                            stageBadge.style.display = 'none';
                        } else {
                            stageBadge.textContent = result.approval_stage;
                            stageBadge.style.display = 'inline-flex';
                        }
                    }
                }
                if (result.approver_id) {
                    card.setAttribute('data-approver-id', result.approver_id);
                }
                if (result.approver_name) {
                    card.setAttribute('data-approver-name', result.approver_name);
                    const approverNameEl = document.getElementById('card-view-approver-name-' + taskId);
                    if (approverNameEl) {
                        approverNameEl.textContent = result.approver_name;
                        approverNameEl.style.color = 'var(--color-text-primary)';
                    }
                    const approverSelect = document.getElementById('card-input-approver-' + taskId);
                    if (approverSelect && result.approver_id) {
                        approverSelect.value = result.approver_id;
                    }
                }
                if (result.further_approver_id) {
                    card.setAttribute('data-further-approver-id', result.further_approver_id);
                }
                if (result.further_approver_name) {
                    card.setAttribute('data-further-approver-name', result.further_approver_name);
                }
                if (typeof result.has_file !== 'undefined') {
                    card.setAttribute('data-has-file', result.has_file ? 'true' : 'false');
                }
            }

            // Sync campaignDeliverablesData cache
            if (campaignDeliverablesData[taskId]) {
                if (result.approver_id) campaignDeliverablesData[taskId].approver_id = result.approver_id;
                if (result.approver_name) campaignDeliverablesData[taskId].approver_name = result.approver_name;
                if (result.further_approver_id) campaignDeliverablesData[taskId].further_approver_id = result.further_approver_id;
                if (result.further_approver_name) campaignDeliverablesData[taskId].further_approver_name = result.further_approver_name;
                campaignDeliverablesData[taskId].status = targetStatus;
                if (result.approval_stage) campaignDeliverablesData[taskId].approval_stage = result.approval_stage;
            }

            updateCardViewElements(taskId, campaignDeliverablesData[taskId] || result.deliverable);

            // Update revision badges & revision message callouts
            const revCount = (typeof result.revisions !== 'undefined') ? result.revisions : ((result.deliverable && result.deliverable.revisions) || 0);
            const revMsg = (typeof result.revision_instructions !== 'undefined') ? result.revision_instructions : ((result.deliverable && result.deliverable.revision_instructions) || '');
            const hasRevs = (revCount > 0 || Boolean(revMsg));

            // Collapsed view badge (Alert outside)
            const vBadge = document.getElementById('card-view-revision-badge-' + taskId);
            const vNum = document.getElementById('card-view-revision-num-' + taskId);
            if (vBadge) {
                vBadge.style.display = hasRevs ? 'inline-flex' : 'none';
                vBadge.title = revMsg ? ('Revision alert: ' + revMsg) : ('Revision Round ' + (revCount || 1));
            }
            if (vNum) vNum.textContent = revCount || 1;

            // Editor badge
            const eBadge = document.getElementById('card-editor-revision-badge-' + taskId);
            const eNum = document.getElementById('card-editor-revision-num-' + taskId);
            if (eBadge) eBadge.style.display = hasRevs ? 'inline-flex' : 'none';
            if (eNum) eNum.textContent = revCount || 1;

            // Editor message box
            const eBox = document.getElementById('card-editor-revision-box-' + taskId);
            const eText = document.getElementById('card-editor-revision-text-' + taskId);
            const eBoxNum = document.getElementById('card-editor-revision-box-num-' + taskId);
            if (eBox) eBox.style.display = revMsg ? 'block' : 'none';
            if (eText) eText.textContent = revMsg;
            if (eBoxNum) eBoxNum.textContent = 'Round ' + (revCount || 1);

            // Readonly badge, message box & row
            const roBadge = document.getElementById('card-readonly-revision-badge-' + taskId);
            const roNum = document.getElementById('card-readonly-revision-num-' + taskId);
            if (roBadge) roBadge.style.display = hasRevs ? 'inline-flex' : 'none';
            if (roNum) roNum.textContent = revCount || 1;

            const roBox = document.getElementById('card-readonly-revision-box-' + taskId);
            const roText = document.getElementById('card-readonly-revision-text-' + taskId);
            const roBoxNum = document.getElementById('card-readonly-revision-box-num-' + taskId);
            if (roBox) roBox.style.display = revMsg ? 'block' : 'none';
            if (roText) roText.textContent = revMsg;
            if (roBoxNum) roBoxNum.textContent = 'Round ' + (revCount || 1);

            const roRow = document.getElementById('card-readonly-revisions-row-' + taskId);
            const roTotal = document.getElementById('card-readonly-revisions-total-' + taskId);
            if (roRow) roRow.style.display = hasRevs ? 'flex' : 'none';
            if (roTotal) roTotal.textContent = revCount || 1;

            // In-memory projectDeliverables update
            if (window.projectDeliverables && window.projectDeliverables[taskId]) {
                window.projectDeliverables[taskId].status = targetStatus;
                if (result.approval_stage) window.projectDeliverables[taskId].approval_stage = result.approval_stage;
                window.projectDeliverables[taskId].revisions = revCount;
                window.projectDeliverables[taskId].revision_instructions = revMsg;
                if (result.deliverable) {
                    window.projectDeliverables[taskId] = Object.assign(window.projectDeliverables[taskId], result.deliverable);
                }
            }

            // Sync campaignDeliverablesData cache
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].status = targetStatus;
                if (result.approval_stage) campaignDeliverablesData[taskId].approval_stage = result.approval_stage;
                if (result.approver_id) campaignDeliverablesData[taskId].approver_id = result.approver_id;
                if (result.approver_name) campaignDeliverablesData[taskId].approver_name = result.approver_name;
                campaignDeliverablesData[taskId].revisions = revCount;
                campaignDeliverablesData[taskId].revision_instructions = revMsg;
                if (result.deliverable) {
                    if (typeof extractRevisionsHistory === 'function') {
                        campaignDeliverablesData[taskId].revisions_history = extractRevisionsHistory(result.deliverable, campaignDeliverablesData[taskId]);
                    }
                    if (typeof extractApprovalsHistory === 'function') {
                        campaignDeliverablesData[taskId].approvals_history = extractApprovalsHistory(result.deliverable, campaignDeliverablesData[taskId]);
                    }
                    if (typeof extractReassignmentsHistory === 'function') {
                        campaignDeliverablesData[taskId].reassignments_history = extractReassignmentsHistory(result.deliverable, campaignDeliverablesData[taskId]);
                    }
                }
            }

            // If the Deliverable Details modal is currently open for this task, re-render it immediately!
            const detailsModal = document.getElementById('campaignDetailsModalOverlay');
            if (detailsModal && detailsModal.style.display !== 'none' && detailsModal.dataset.currentTaskId == taskId) {
                if (typeof renderCampaignDetailsModalContent === 'function' && campaignDeliverablesData[taskId]) {
                    renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
                }
            }

            const currentData = (window.projectDeliverables && window.projectDeliverables[taskId]) || result.deliverable || {};
            updateCardArtworkUI(taskId, currentData);
            if (card && typeof result.can_move !== 'undefined') {
                card.setAttribute('data-can-move', result.can_move ? 'true' : 'false');
                card.setAttribute('draggable', result.can_move ? 'true' : 'false');
                card.style.cursor = result.can_move ? 'grab' : 'pointer';
                if (!result.can_move) {
                    const approverName = result.approver_name || card.getAttribute('data-approver-name') || 'the assigned approver';
                    const reason = (targetStatus === 'Approval Stage')
                        ? `Submitted to ${approverName}. Only that approver can approve or return this deliverable.`
                        : (targetStatus === 'Done' ? 'This deliverable is completed. Only an approver or admin can move it.' : 'Only the assigned person can move this deliverable.');
                    card.setAttribute('data-restriction-reason', reason);
                    card.title = reason;
                } else {
                    card.removeAttribute('data-restriction-reason');
                    card.title = '';
                }
            }
            if (isClosing && typeof window.hideDeliverableClosingOverlay === 'function') {
                window.hideDeliverableClosingOverlay(350);
            }
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Status updated', type: 'success' } }));
            return result;
        }
    } catch (err) {
        if (isClosing && typeof window.hideDeliverableClosingOverlay === 'function') {
            window.hideDeliverableClosingOverlay();
        }
        console.error('Kanban move error:', err);
        if (card && oldContainer) {
            oldContainer.appendChild(card);
            card.setAttribute('data-status', oldStatus);
            updateCardStatusUI(card, oldStatus);
            recalculateKanbanCounts();
        }
        alert('Network error while updating deliverable status.');
        throw err;
    }
}

let pendingUploadAction = null;

function openUploadDeliverableModal(taskId, targetStatus, oldStatus, card) {
    pendingUploadAction = { taskId, targetStatus, oldStatus, card };
    const modal = document.getElementById('uploadDeliverableModal');
    const titleEl = document.getElementById('uploadDeliverableModalTaskTitle');
    const cardTitle = card.querySelector('#card-view-title-' + taskId)?.textContent || 'Deliverable';
    if (titleEl) titleEl.textContent = cardTitle.trim();

    const fileInput = document.getElementById('uploadDeliverableModalFileInput');
    if (fileInput) fileInput.value = '';
    const fileLabel = document.getElementById('uploadDeliverableModalFileLabel');
    if (fileLabel) fileLabel.textContent = 'Choose file(s)…';

    const currentApproverId = card ? card.getAttribute('data-approver-id') : null;
    const approverGroup = document.getElementById('uploadDeliverableApproverGroup');
    const select = document.getElementById('uploadDeliverableApproverSelect');

    if (approverGroup) approverGroup.style.display = 'block';
    if (select) {
        const defaultApprId = (currentApproverId && currentApproverId !== 'null' && currentApproverId !== '0')
            ? currentApproverId
            : (kanbanProjectBrandManagerId || kanbanProjectExplicitApproverId);
        populateApproverDropdown(select, defaultApprId);
    }

    if (modal) modal.style.display = 'flex';
}

function populateApproverDropdown(selectEl, selectedId) {
    if (!selectEl) return;
    selectEl.innerHTML = '<option value="">Choose an Approver…</option>';

    const bmUsers = kanbanSelectableApprovers.filter(u => u.role === 'Brand Manager');
    const apprUsers = kanbanSelectableApprovers.filter(u => ['Approver', 'Approver Coordinator'].includes(u.role));
    const mgmtUsers = kanbanSelectableApprovers.filter(u => !['Brand Manager', 'Approver', 'Approver Coordinator'].includes(u.role));

    if (bmUsers.length > 0) {
        const group = document.createElement('optgroup');
        group.label = 'Brand Managers';
        bmUsers.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = `${u.name} (Brand Manager)`;
            group.appendChild(opt);
        });
        selectEl.appendChild(group);
    }

    if (apprUsers.length > 0) {
        const group = document.createElement('optgroup');
        group.label = 'Approvers';
        apprUsers.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = `${u.name} (${u.role})`;
            group.appendChild(opt);
        });
        selectEl.appendChild(group);
    }

    if (mgmtUsers.length > 0) {
        const group = document.createElement('optgroup');
        group.label = 'Management & Admins';
        mgmtUsers.forEach(u => {
            const opt = document.createElement('option');
            opt.value = u.id;
            opt.textContent = `${u.name} (${u.role})`;
            group.appendChild(opt);
        });
        selectEl.appendChild(group);
    }

    if (selectedId && selectEl.querySelector(`option[value="${selectedId}"]`)) {
        selectEl.value = selectedId;
    } else {
        selectEl.value = '';
    }
}

function closeUploadDeliverableModal() {
    const modal = document.getElementById('uploadDeliverableModal');
    if (modal) modal.style.display = 'none';
    pendingUploadAction = null;
}

async function confirmUploadDeliverable() {
    if (!pendingUploadAction) return;
    const { taskId, targetStatus, oldStatus, card } = pendingUploadAction;

    const fileInput = document.getElementById('uploadDeliverableModalFileInput');
    if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
        alert('Please select a deliverable file or design to upload.');
        return;
    }

    let approverId = '';
    const select = document.getElementById('uploadDeliverableApproverSelect');
    if (select && select.value) {
        approverId = select.value;
    } else {
        approverId = card ? card.getAttribute('data-approver-id') : null;
    }
    if (!approverId || approverId === 'null' || approverId === '0' || approverId.trim() === '') {
        alert('Please select an approver before submitting.');
        return;
    }

    const submitBtn = document.getElementById('uploadDeliverableModalSubmitBtn');
    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = `
            <span style="display:inline-flex;align-items:center;gap:6px;">
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation:spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" style="opacity:0.25;"></circle><path fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" style="opacity:0.75;"></path></svg>
                <span>Uploading file & submitting…</span>
            </span>
        `;
    }

    const fd = new FormData();
    fd.append('action', 'save_only');
    const files = Array.from(fileInput.files);
    files.forEach(f => fd.append('final_designs_files[]', f));
    if (files.length === 1) fd.append('final_designs_file', files[0]);

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
    const fileNames = files.map(f => f.name).join(', ');

    if (window.showHighlightedUpload) {
        window.showHighlightedUpload({
            title: 'Uploading Deliverable Artwork…',
            filename: fileNames,
            type: 'artwork',
            percent: 15,
            status: 'Uploading file to server…'
        });
    }

    try {
        const data = await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', `/deliverables/${taskId}/submit`);
            xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken || '');
            xhr.setRequestHeader('Accept', 'application/json');

            xhr.upload.onprogress = function(e) {
                if (e.lengthComputable && window.updateHighlightedUpload) {
                    const pct = Math.round((e.loaded / e.total) * 92);
                    window.updateHighlightedUpload(pct, `Uploading ${files.length > 1 ? files.length + ' files' : ''} (${pct}%)…`);
                }
            };

            xhr.onload = function() {
                try {
                    const res = JSON.parse(xhr.responseText || '{}');
                    if (xhr.status >= 200 && xhr.status < 300 && res.success) {
                        if (window.updateHighlightedUpload) {
                            window.updateHighlightedUpload(100, 'Finishing up…');
                        }
                        setTimeout(() => {
                            if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                            resolve(res);
                        }, 250);
                    } else {
                        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                        reject(new Error(res.message || 'Upload failed with status ' + xhr.status));
                    }
                } catch(e) {
                    if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                    reject(e);
                }
            };

            xhr.onerror = function() {
                if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                reject(new Error('Network error uploading file.'));
            };

            xhr.send(fd);
        });

        // File uploaded! Mark card
        card.setAttribute('data-has-file', 'true');
        if (data && data.deliverable && campaignDeliverablesData[taskId]) {
            campaignDeliverablesData[taskId].final_designs_list = data.deliverable.final_designs_list || [];
            campaignDeliverablesData[taskId].final_designs_urls_list = data.deliverable.final_designs_urls_list || [];
            campaignDeliverablesData[taskId].has_artwork = true;
        }
        closeUploadDeliverableModal();

        // Now execute the kanban move to Approval Stage
        executeKanbanMove(taskId, targetStatus, oldStatus, card, { approver_id: approverId });
    } catch (err) {
        console.error('Error submitting file and moving to approval:', err);
        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
        alert(err.message || 'Network error while uploading file.');
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = 'Upload & Submit to Approval';
        }
    }
}

function openAssignApproverModal(taskId, targetStatus, oldStatus, card) {
    if (!card) card = document.getElementById('kanban-card-' + taskId);
    pendingApproverAction = { taskId, targetStatus, oldStatus, card };
    const modal = document.getElementById('assignApproverModal');
    const titleEl = document.getElementById('assignApproverModalTaskTitle');
    const cardTitle = (card && card.querySelector('#card-view-title-' + taskId)?.textContent) 
        || (campaignDeliverablesData[taskId]?.title) 
        || 'Deliverable';
    if (titleEl) titleEl.textContent = cardTitle.trim();

    const select = document.getElementById('assignApproverModalSelect');
    if (select) {
        const currentApproverId = card ? card.getAttribute('data-approver-id') : (campaignDeliverablesData[taskId]?.approver_id);
        const defaultApprId = (currentApproverId && currentApproverId !== 'null' && currentApproverId !== '0')
            ? currentApproverId
            : (kanbanProjectBrandManagerId || kanbanProjectExplicitApproverId);
        populateApproverDropdown(select, defaultApprId);
    }
    if (modal) modal.style.display = 'flex';
}

function closeAssignApproverModal() {
    const modal = document.getElementById('assignApproverModal');
    if (modal) modal.style.display = 'none';
    pendingApproverAction = null;
}

function confirmAssignApprover() {
    if (!pendingApproverAction) return;
    const select = document.getElementById('assignApproverModalSelect');
    const approverId = select ? select.value : '';
    if (!approverId) {
        alert('Please select an approver.');
        return;
    }
    const { taskId, targetStatus, oldStatus, card } = pendingApproverAction;
    closeAssignApproverModal();
    executeKanbanMove(taskId, targetStatus, oldStatus, card, { approver_id: approverId });
}

function openRevisionPromptModal(taskId, targetStatus, oldStatus, card) {
    if (!card) card = document.getElementById('kanban-card-' + taskId);
    // Revisions must always route to In Progress
    targetStatus = 'In Progress';
    pendingRevisionAction = { taskId, targetStatus, oldStatus, card };
    const modal = document.getElementById('revisionPromptModal');
    const titleEl = document.getElementById('revisionPromptTaskTitle');
    const cardTitle = (card && card.querySelector('#card-view-title-' + taskId)?.textContent) 
        || document.getElementById('card-view-title-' + taskId)?.textContent 
        || (campaignDeliverablesData[taskId]?.title)
        || 'Deliverable';
    if (titleEl) titleEl.textContent = cardTitle.trim();

    const textarea = document.getElementById('revisionPromptInstructions');
    if (textarea) textarea.value = '';

    if (modal) modal.style.display = 'flex';
}

function closeRevisionPromptModal() {
    const modal = document.getElementById('revisionPromptModal');
    if (modal) modal.style.display = 'none';
    pendingRevisionAction = null;
}

async function confirmRevisionPrompt() {
    if (!pendingRevisionAction) return;
    const { taskId, targetStatus, oldStatus, card } = pendingRevisionAction;
    const textarea = document.getElementById('revisionPromptInstructions');
    const instructions = textarea ? textarea.value.trim() : '';

    const submitBtn = document.getElementById('revisionPromptSubmitBtn');
    const cancelBtn = document.getElementById('revisionPromptCancelBtn');
    const closeXBtn = document.getElementById('revisionPromptCloseXBtn');

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.style.opacity = '0.85';
        submitBtn.style.cursor = 'not-allowed';
        submitBtn.innerHTML = `
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation: spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" style="opacity:0.25;"></circle><path fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" style="opacity:0.75;"></path></svg>
            <span>Submitting Revision…</span>
        `;
    }
    if (cancelBtn) cancelBtn.disabled = true;
    if (closeXBtn) closeXBtn.disabled = true;

    try {
        await executeKanbanMove(taskId, 'In Progress', oldStatus, card, { revision_instructions: instructions });
        closeRevisionPromptModal();
    } catch (err) {
        console.error('Failed to submit revision request:', err);
    } finally {
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.style.opacity = '1';
            submitBtn.style.cursor = 'pointer';
            submitBtn.innerHTML = `
                <span>Request Revision</span>
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
            `;
        }
        if (cancelBtn) cancelBtn.disabled = false;
        if (closeXBtn) closeXBtn.disabled = false;
    }
}

function updateCardStatusUI(card, status) {
    // Optionally update badge text or border accent
    if (status === 'Done') {
        card.style.borderLeft = '3px solid #10b981';
    } else if (status === 'Approval Stage' || status === 'Approval' || status === 'Review' || status === 'Under Review') {
        card.style.borderLeft = '3px solid #f59e0b';
    } else if (status === 'In Progress') {
        card.style.borderLeft = '3px solid #6366f1';
    } else {
        card.style.borderLeft = '3px solid var(--color-border-primary)';
    }
}

function recalculateKanbanCounts() {
    const todoCount = document.querySelectorAll('#cards-container-todo .kanban-card:not(.assigned-filtered-out)').length;
    const inprogressCount = document.querySelectorAll('#cards-container-inprogress .kanban-card:not(.assigned-filtered-out)').length;
    const approvalCount = document.querySelectorAll('#cards-container-approval .kanban-card:not(.assigned-filtered-out)').length;
    const completeCount = document.querySelectorAll('#cards-container-complete .kanban-card:not(.assigned-filtered-out)').length;

    const elTodo = document.getElementById('badge-count-todo');
    const elInprogress = document.getElementById('badge-count-inprogress');
    const elApproval = document.getElementById('badge-count-approval');
    const elComplete = document.getElementById('badge-count-complete');

    if (elTodo) elTodo.textContent = todoCount;
    if (elInprogress) elInprogress.textContent = inprogressCount;
    if (elApproval) elApproval.textContent = approvalCount;
    if (elComplete) elComplete.textContent = completeCount;
}

function openInlineCreator(colKey) {
    const creator = document.getElementById('inline-creator-' + colKey);
    const btn = document.getElementById('btn-open-creator-' + colKey);
    if (creator) {
        creator.style.display = 'block';
        justOpenedInlineCreator = colKey;
        setTimeout(() => {
            if (justOpenedInlineCreator === colKey) justOpenedInlineCreator = null;
        }, 100);

        const titleInput = creator.querySelector('input[name="task_title"]');
        if (titleInput) {
            titleInput.focus();
        }
    }
    if (btn) btn.style.display = 'none';
}

function closeInlineCreator(colKey) {
    const creator = document.getElementById('inline-creator-' + colKey);
    const btn = document.getElementById('btn-open-creator-' + colKey);
    if (creator) {
        creator.style.display = 'none';
        const form = creator.querySelector('form');
        if (form) form.reset();
    }
    if (btn) btn.style.display = 'inline-flex';
}

async function submitInlineTask(event, colKey, statusValue) {
    event.preventDefault();
    const creator = document.getElementById('inline-creator-' + colKey);
    if (!creator) return;

    const titleInput = creator.querySelector('input[name="task_title"]');
    const title = titleInput ? titleInput.value.trim() : '';
    if (!title) {
        alert('Please enter a task name.');
        if (titleInput) titleInput.focus();
        return;
    }

    const postTypeSelect = creator.querySelector('select[name="post_type"]');
    const assigneeSelect = creator.querySelector('select[name="writer_id"]');
    const approverSelect = creator.querySelector('select[name="approver_id"]');
    const deadlineInput = creator.querySelector('input[name="deadline"]');
    const prioritySelect = creator.querySelector('select[name="priority"]');

    const postType = postTypeSelect ? postTypeSelect.value : 'Outlines';
    const writerId = assigneeSelect && assigneeSelect.value ? assigneeSelect.value : null;
    const approverId = approverSelect && approverSelect.value ? approverSelect.value : null;
    const deadline = deadlineInput && deadlineInput.value ? deadlineInput.value : null;
    const priority = prioritySelect ? prioritySelect.value : 'Medium';

    if (deadline) {
        const selDate = new Date(deadline + 'T00:00:00');
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        if (selDate < today) {
            alert('Due date cannot be before today.');
            if (deadlineInput) deadlineInput.focus();
            return;
        }
    }

    const saveBtn = creator.querySelector('button[type="submit"]');
    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = 'Saving…';
    }

    try {
        const response = await fetch('/projects/{{ $project->id }}/campaign-kanban/quick-store', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
            body: JSON.stringify({
                title: title,
                status: statusValue,
                post_type: postType,
                writer_id: writerId,
                approver_id: approverId,
                deadline: deadline,
                priority: priority,
            })
        });

        const result = await response.json();
        if (response.ok && result.success && result.deliverable) {
            // Insert card into container
            const d = result.deliverable;
            insertCreatedCardIntoColumn(colKey, d);
            closeInlineCreator(colKey);
            recalculateKanbanCounts();
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Task created successfully', type: 'success' } }));
        } else {
            window.dispatchEvent(new CustomEvent('toast', { detail: { message: result.message || 'Failed to create task.', type: 'error' } }));
        }
    } catch (err) {
        console.error('Error creating inline task:', err);
        alert('Network error while saving deliverable.');
    } finally {
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.innerHTML = 'Save ↵';
        }
    }
}

function escapeHtml(text) {
    if (text === null || text === undefined) return '';
    return String(text)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

function insertCreatedCardIntoColumn(colKey, d) {
    let containerId = 'cards-container-' + colKey;
    const container = document.getElementById(containerId);
    if (!container) return;

    if (d && d.id) {
        campaignDeliverablesData[d.id] = {
            id: d.id,
            title: d.title || '',
            post_type: d.post_type || 'Outlines',
            status: d.status || 'To Do',
            priority: d.priority || 'Medium',
            deadline: d.deadline || null,
            deadline_formatted: d.deadline ? formatDateDisplay(d.deadline) : null,
            concept: d.concept || '',
            caption: d.caption || '',
            post_copy: d.post_copy || d.subtask_copy || '',
            notes: d.notes || '',
            description: d.description || '',
            reference_files_list: extractReferenceFiles(d),
            reference_urls_list: extractReferenceUrls(d),
            final_designs_list: extractArtworkFiles(d),
            final_designs_urls_list: extractArtworkUrls(d),
            has_artwork: Boolean(d.has_artwork || (d.final_designs_list && d.final_designs_list.length > 0)),
            writer_id: d.writer_id || null,
            designer_id: d.designer_id || null,
            approver_id: d.approver_id || null,
            created_by: d.created_by || null,
            assignee_name: d.assignee_name || 'Unassigned',
            approver_name: d.approver_name || null,
            created_at_formatted: d.created_at ? formatDateDisplay(d.created_at) : null
        };
    }

    const initial = d.assignee_name && d.assignee_name !== 'Unassigned' 
        ? d.assignee_name.trim().charAt(0).toUpperCase() 
        : 'U';

    const prio = d.priority || 'Medium';
    const prioColor = (prio === 'High Priority' || prio === 'Urgent' || prio === 'High') ? '#ef4444' : (prio === 'Low' ? '#64748b' : '#10b981');

    let borderLeft = 'border-left: 3px solid #94a3b8;';
    if (d.status === 'Done' || d.status === 'Completed' || d.status === 'Complete') {
        borderLeft = 'border-left: 3px solid #10b981;';
    } else if (d.status === 'Approval Stage' || d.status === 'Approval' || d.status === 'Review' || d.status === 'Under Review') {
        borderLeft = 'border-left: 3px solid #f59e0b;';
    } else if (d.status === 'In Progress' || d.status === 'on hold') {
        borderLeft = 'border-left: 3px solid #6366f1;';
    }

    let formattedDate = '';
    let rawDate = '';
    if (d.deadline) {
        try {
            const dt = new Date(d.deadline);
            formattedDate = dt.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
            rawDate = dt.toISOString().split('T')[0];
        } catch(e) {
            formattedDate = d.deadline;
            rawDate = d.deadline;
        }
    }

    // Build post type options
    let postTypeOptions = '';
    kanbanSubtaskTypes.forEach(st => {
        const isSelected = (st.name.toLowerCase() === (d.post_type || '').toLowerCase()) ? 'selected' : '';
        postTypeOptions += `<option value="${escapeHtml(st.name)}" style="background: var(--bg-card); color: var(--text-card-title);" ${isSelected}>${escapeHtml(st.name)}</option>`;
    });

    // Build assignee options
    let assigneeOptions = `<option value="" style="background: var(--bg-card); color: var(--text-card-title);">Add assignee…</option>`;
    kanbanSelectableUsers.forEach(u => {
        const isSelected = (d.writer_id == u.id) ? 'selected' : '';
        assigneeOptions += `<option value="${u.id}" style="background: var(--bg-card); color: var(--text-card-title);" ${isSelected}>${escapeHtml(u.name)} (${escapeHtml(u.role)})</option>`;
    });

    // Build approver options
    let approverOptions = `<option value="" style="background: var(--bg-card); color: var(--text-card-title);">Add approver…</option>`;
    kanbanSelectableUsers.forEach(u => {
        const isSelected = (d.approver_id == u.id) ? 'selected' : '';
        approverOptions += `<option value="${u.id}" style="background: var(--bg-card); color: var(--text-card-title);" ${isSelected}>${escapeHtml(u.name)} (${escapeHtml(u.role)})</option>`;
    });

    const perm = checkCardMovePermission(d);
    const canMove = perm.canMove;
    const restrictionReason = perm.reason;
    const isColToDo = (colKey === 'todo' || (d.status || '').toLowerCase() === 'to do');

    const creatorId = d.created_by || d.effective_creator_id || null;
    const isCreator = creatorId && kanbanCurrentUserId == creatorId;
    const assignedId = d.writer_id || d.designer_id || d.coordinator_id || null;
    const isAssignee = (assignedId && kanbanCurrentUserId == assignedId);

    const pType = (d.post_type || '').toLowerCase().trim();
    const isOutline = (pType === 'outlines' || pType === 'outline');
    const needsDesigner = isOutline && (!d.designer_id || d.approval_stage === 'Coordinator');
    const hasAssignee = !needsDesigner && Boolean(assignedId);

    // Once the deliverable is assigned to a person, only assigned person and admin has accessibility to make changes
    const canEdit = hasAssignee
        ? Boolean(kanbanIsAdmin || isAssignee)
        : Boolean(kanbanIsAdmin || isCreator || kanbanCanManageDeliverables);
    const canUploadArtwork = hasAssignee
        ? Boolean(kanbanIsAdmin || isAssignee)
        : Boolean(kanbanIsAdmin || isCreator);
    const canReassignThis = canUserReassignDeliverable(d);
    const hasArtwork = Boolean(d.has_artwork || d.final_designs || d.final_designs_link || (d.final_designs_list && d.final_designs_list.length > 0));
    const isInProgress = (d.status === 'In Progress');
    const stLower = (d.status || colKey || '').toLowerCase().trim();
    const isInApprovalCol = ['approval stage', 'approval', 'review', 'under review'].includes(stLower);
    const isDoneCol = ['done', 'completed', 'complete'].includes(stLower);

    let assigneeDisplay = 'Unassigned';
    let badgeClass = 'is-unassigned';
    let badgeColor = 'var(--text-card-sub)';
    let badgeBg = 'var(--bg-column)';
    let badgeBorder = '1px solid var(--border-card)';

    if (isInApprovalCol || isDoneCol) {
        const approverName = d.approver_name || 'Approver';
        assigneeDisplay = approverName;
        badgeClass = (approverName && approverName !== 'Unassigned' && approverName !== 'Approver') ? 'is-assigned' : 'is-unassigned';
        badgeColor = 'var(--badge-blue-text, #93c5fd)';
        badgeBg = 'var(--badge-blue-bg, rgba(59,130,246,0.18))';
        badgeBorder = 'var(--badge-blue-border, 1px solid rgba(147,197,253,0.35))';
    } else if (needsDesigner) {
        assigneeDisplay = 'Assign Designer';
        badgeClass = 'is-needs-designer';
        badgeColor = '';
        badgeBg = '';
        badgeBorder = '';
    } else if (hasAssignee) {
        assigneeDisplay = d.assignee_name || 'Assigned';
        badgeClass = 'is-assigned';
        badgeColor = 'var(--badge-blue-text, #93c5fd)';
        badgeBg = 'var(--badge-blue-bg, rgba(59,130,246,0.18))';
        badgeBorder = 'var(--badge-blue-border, 1px solid rgba(147,197,253,0.35))';
    }
    const stageDisplay = d.approval_stage || d.stage || '';
    const isAssign = isAssignStageName(stageDisplay);

    const revCount = d.revisions || 0;
    const revMsg = d.revision_instructions || '';
    const hasRevs = (revCount > 0 || Boolean(revMsg));

    let referencesHtml = '';
    let refFiles = d.reference_files_list || [];
    if (!Array.isArray(refFiles)) refFiles = refFiles ? [refFiles] : [];
    let refUrls = d.reference_urls_list || [];
    if (!Array.isArray(refUrls)) refUrls = refUrls ? [refUrls] : [];
    const totalRefs = refFiles.length + refUrls.length;

    if (totalRefs > 0) {
        let refItemsHtml = '';
        refFiles.forEach((rUrl) => {
            const cleanUrl = rUrl.split('?')[0];
            const rawFilename = cleanUrl.substring(cleanUrl.lastIndexOf('/') + 1);
            let filename = decodeURIComponent(rawFilename) || 'Reference File';
            const ext = filename.split('.').pop().toLowerCase();
            const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);

            const iconHtml = isImg
                ? `<img src="${rUrl}" alt="" style="width: 16px; height: 16px; border-radius: 3px; object-fit: cover; flex-shrink: 0;">`
                : `<div style="width: 16px; height: 16px; border-radius: 3px; background: rgba(2, 132, 199, 0.12); color: #0284c7; display: flex; align-items: center; justify-content: center; font-size: 8px; font-weight: 800; flex-shrink: 0;">${escapeHtml(ext ? ext.substring(0,3).toUpperCase() : 'DOC')}</div>`;

            refItemsHtml += `
                <div style="display: flex; align-items: center; gap: 4px; padding: 3px 6px; border-radius: 6px; background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary); cursor: pointer; flex-shrink: 0; max-width: 140px;"
                     onclick="event.stopPropagation(); previewDeliverableArtwork('${escapeHtml(rUrl)}', '${escapeHtml(filename)}', '${escapeHtml(rUrl)}')"
                     title="Click to preview ${escapeHtml(filename)}">
                    ${iconHtml}
                    <span style="font-size: 10px; font-weight: 600; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">${escapeHtml(filename)}</span>
                </div>
            `;
        });
        refUrls.forEach((uUrl) => {
            refItemsHtml += `
                <a href="${escapeHtml(uUrl)}" target="_blank" onclick="event.stopPropagation()" style="display: inline-flex; align-items: center; gap: 4px; padding: 3px 6px; border-radius: 6px; background: rgba(2, 132, 199, 0.08); border: 1px solid rgba(2, 132, 199, 0.2); color: #0284c7; font-size: 10px; font-weight: 600; text-decoration: none; flex-shrink: 0;" title="${escapeHtml(uUrl)}">
                    <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                    <span>Link</span>
                </a>
            `;
        });

        referencesHtml = `
            <div style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--color-border-primary);" onclick="event.stopPropagation()">
                <div style="display: flex; align-items: center; margin-bottom: 6px;">
                    <span style="font-size: 10.5px; font-weight: 700; color: #0284c7; display: inline-flex; align-items: center; gap: 4px;">
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                        <span>References (${totalRefs})</span>
                    </span>
                </div>
                <div style="display: flex; gap: 6px; overflow-x: auto; padding-bottom: 4px; scrollbar-width: thin;">
                    ${refItemsHtml}
                </div>
            </div>
        `;
    }

    let uploadedWorkHtml = '';
    let cardFiles = d.final_designs_list || [];
    if (!Array.isArray(cardFiles)) cardFiles = cardFiles ? [cardFiles] : [];
    const hasCardFiles = cardFiles.length > 0;

    if (hasCardFiles || !isColToDo || canUploadArtwork) {
        if (hasCardFiles) {
            let itemsHtml = '';
            cardFiles.forEach((fUrl, idx) => {
                const cleanUrl = fUrl.split('?')[0];
                const rawFilename = cleanUrl.substring(cleanUrl.lastIndexOf('/') + 1);
                let filename = decodeURIComponent(rawFilename);
                if (!filename) filename = 'File ' + (idx + 1);
                const ext = filename.split('.').pop().toLowerCase();
                const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);

                const iconHtml = isImg
                    ? `<img src="${fUrl}" alt="" style="width: 18px; height: 18px; border-radius: 3px; object-fit: cover; flex-shrink: 0; border: 1px solid var(--color-border-primary);">`
                    : `<div style="width: 18px; height: 18px; border-radius: 3px; background: rgba(59,130,246,0.12); color: #2563eb; display: flex; align-items: center; justify-content: center; flex-shrink: 0;"><svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg></div>`;

                const downloadUrl = `/deliverables/${d.id}/download-artwork/${idx}`;

                itemsHtml += `
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; padding: 4px 6px; border-radius: 6px; background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary);">
                        <div style="display: flex; align-items: center; gap: 5px; min-width: 0; flex: 1; cursor: pointer;" 
                             data-file-url="${escapeHtml(fUrl)}" 
                             data-filename="${escapeHtml(filename)}" 
                             data-download-url="${escapeHtml(downloadUrl)}" 
                             onclick="event.stopPropagation(); previewDeliverableArtwork(this);" 
                             title="Click to view file">
                            ${iconHtml}
                            <span style="font-size: 11px; font-weight: 600; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(filename)}">${escapeHtml(filename)}</span>
                        </div>
                        <div style="display: inline-flex; align-items: center; gap: 4px; flex-shrink: 0;">
                            <button type="button" 
                                    data-file-url="${escapeHtml(fUrl)}" 
                                    data-filename="${escapeHtml(filename)}" 
                                    data-download-url="${escapeHtml(downloadUrl)}" 
                                    onclick="event.stopPropagation(); previewDeliverableArtwork(this);" 
                                    style="font-size: 10px; font-weight: 700; color: #3b82f6; border: none; cursor: pointer; padding: 2px 7px; border-radius: 4px; background: rgba(59,130,246,0.1); line-height: 1.4;" 
                                    title="View in popup">View</button>
                            ${canUploadArtwork ? `<button type="button" onclick="event.stopPropagation(); quickRemoveDeliverableFile(${d.id}, ${idx})" style="background: transparent; border: none; cursor: pointer; color: #ef4444; font-size: 11px; font-weight: 800; padding: 1px 3px; border-radius: 3px; line-height: 1;" title="Remove this file">✕</button>` : ''}
                        </div>
                    </div>
                `;
            });

            uploadedWorkHtml = `
                <div id="card-upload-box-${d.id}" class="card-upload-box card-upload-box-${d.id}" style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--color-border-primary);" onclick="event.stopPropagation()">
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                        <span style="font-size: 10.5px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 4px;">
                            <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            <span>Uploaded Work (${cardFiles.length})</span>
                        </span>
                        ${(canUploadArtwork && !isColToDo) ? `
                        <label class="card-add-file-label card-add-file-label-${d.id}" style="cursor: pointer; font-size: 10.5px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 2px;" title="Upload additional file or image" onclick="event.stopPropagation()">
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                            <span>Add</span>
                            <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${d.id})">
                        </label>
                        ` : ''}
                    </div>
                    <div id="card-files-list-${d.id}" style="display: flex; flex-direction: column; gap: 4px;">
                        ${itemsHtml}
                    </div>
                </div>
            `;
        } else if (canUploadArtwork) {
            uploadedWorkHtml = `
                <div id="card-upload-box-${d.id}" class="card-upload-box card-upload-box-${d.id}" style="display: ${isColToDo ? 'none' : 'block'}; margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--color-border-primary);" onclick="event.stopPropagation()">
                    <label style="display: flex; align-items: center; justify-content: center; gap: 6px; width: 100%; padding: 7px 10px; border-radius: 8px; background: rgba(16, 185, 129, 0.1); border: 1.5px dashed rgba(16, 185, 129, 0.45); color: #10b981; font-size: 11.5px; font-weight: 700; cursor: pointer; transition: all 0.15s ease; box-sizing: border-box;" 
                           onmouseover="this.style.background='rgba(16, 185, 129, 0.2)'; this.style.borderColor='#10b981';" 
                           onmouseout="this.style.background='rgba(16, 185, 129, 0.1)'; this.style.borderColor='rgba(16, 185, 129, 0.45)';"
                           onclick="event.stopPropagation()">
                        <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.3"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                        <span id="card-upload-label-${d.id}">Upload Work (Image or File)</span>
                        <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${d.id})">
                    </label>
                </div>
            `;
        } else if (!isColToDo) {
            uploadedWorkHtml = `
                <div id="card-upload-box-${d.id}" class="card-upload-box card-upload-box-${d.id}" style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed var(--color-border-primary);" onclick="event.stopPropagation()">
                    <div style="font-size: 10.5px; font-weight: 600; color: var(--color-text-secondary); text-align: center;">
                        Waiting for assignee to upload deliverable work
                    </div>
                </div>
            `;
        }
    }

    const cardHtml = `
        <div class="kanban-card" 
             id="kanban-card-${d.id}"
             data-id="${d.id}"
             data-assigned="${(d.is_assigned_to_user ?? false) ? '1' : '0'}"
             data-status="${escapeHtml(d.status || 'To Do')}"
             data-approver-id="${d.approver_id || ''}"
             data-approver-name="${escapeHtml(d.approver_name || '')}"
             data-creator-id="${creatorId || ''}"
             data-can-edit="${canEdit ? 'true' : 'false'}"
             data-can-manage="${canEdit ? 'true' : 'false'}"
             data-can-move="${canMove ? 'true' : 'false'}"
             data-needs-designer="${needsDesigner ? '1' : '0'}"
             data-has-file="${hasArtwork ? 'true' : 'false'}"
             data-restriction-reason="${escapeHtml(restrictionReason)}"
             draggable="${canMove ? 'true' : 'false'}"
             ondragstart="kanbanOnDragStart(event, ${d.id})"
             ondragend="kanbanOnDragEnd(event)"
             onclick="handleCardClick(${d.id})"
             style="background: var(--bg-card); border: 1px solid var(--border-card); ${borderLeft} border-radius: 12px; padding: 12px 14px; box-shadow: var(--shadow-card); cursor: ${canMove ? 'grab' : 'pointer'}; transition: all 0.15s ease; position: relative;"
             title="${escapeHtml(restrictionReason)}"
             onmouseover="if(!isCardEditorOpen(${d.id})) { this.style.boxShadow='var(--shadow-card), 0 4px 12px rgba(0,0,0,0.08)'; this.style.transform='translateY(-1px)'; }"
             onmouseout="if(!isCardEditorOpen(${d.id})) { this.style.boxShadow='var(--shadow-card)'; this.style.transform='none'; }">
            
            {{-- Collapsed Card View --}}
            <div class="kanban-card-view" id="kanban-card-view-${d.id}">
                <div style="display: flex; align-items: flex-start; justify-content: space-between; gap: 6px; margin-bottom: 8px; flex-wrap: wrap; row-gap: 5px;">
                    <div style="display: inline-flex; align-items: center; gap: 5px; flex-wrap: wrap; flex: 1 1 auto; min-width: 0;">
                        <span id="card-view-post-type-${d.id}" style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--text-card-sub); background: var(--bg-column); border: 1px solid var(--border-card); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center;">
                            ${escapeHtml(d.post_type || 'Outlines')}
                        </span>
                        ${(isOutline && d.coordinator_name) ? `
                        <span style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: #a855f7; background: rgba(168,85,247,0.12); border: 1px solid rgba(168,85,247,0.3); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center; gap: 3px;" title="Assigned Coordinator: ${escapeHtml(d.coordinator_name)}">
                            <svg width="9" height="9" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                            <span>Coord: ${escapeHtml(d.coordinator_name)}</span>
                        </span>
                        ` : ''}
                        <span id="card-view-stage-${d.id}" style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--badge-blue-text, #93c5fd); background: var(--badge-blue-bg, rgba(59,130,246,0.18)); border: 1px solid var(--badge-blue-border, rgba(147,197,253,0.35)); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: ${isAssign ? 'none' : 'inline-flex'}; align-items: center;">
                            ${escapeHtml(stageDisplay)}
                        </span>
                        {{-- Revision Alert Badge --}}
                        <span id="card-view-revision-badge-${d.id}" 
                              style="font-size: 8.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.02em; color: #ef4444; background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.35); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: ${hasRevs ? 'inline-flex' : 'none'}; align-items: center; gap: 3px;"
                              title="${escapeHtml(revMsg ? ('Revision alert: ' + revMsg) : ('Revision Round ' + (revCount || 1)))}">
                            <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span>REV: <span id="card-view-revision-num-${d.id}">${revCount || 1}</span></span>
                        </span>
                    </div>
                    <span id="card-view-assignee-badge-${d.id}" 
                          class="card-assignee-badge ${badgeClass}"
                          ${canReassignThis ? `onclick="event.stopPropagation(); openCampaignReassignModal(${d.id})"` : `onclick="event.stopPropagation();"`}
                          style="font-size: 9.5px; font-weight: 700; padding: 2px 7px; border-radius: 5px; white-space: nowrap; flex-shrink: 0; display: inline-flex; align-items: center; gap: 4px; cursor: ${canReassignThis ? 'pointer' : 'default'}; transition: all 0.15s; line-height: 1.2;"
                          title="${canReassignThis ? (needsDesigner ? 'Click to assign a designer' : (hasAssignee ? 'Assigned to ' + escapeHtml(assigneeDisplay) + ' (Click to reassign)' : 'Click to assign')) : (needsDesigner ? 'Needs Designer' : (hasAssignee ? 'Assigned to ' + escapeHtml(assigneeDisplay) : 'Unassigned'))}">
                        ${needsDesigner ? `<svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>` : ''}
                        <span>${escapeHtml(assigneeDisplay)}</span>
                    </span>
                </div>

                <h4 id="card-view-title-${d.id}" style="margin: 0 0 8px 0; font-size: 13.5px; font-weight: 700; color: var(--text-card-title); line-height: 1.35; letter-spacing: -0.01em;">
                    ${escapeHtml(d.title)}
                </h4>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding-top: 6px; border-top: 1px solid var(--border-card); margin-top: 4px;">
                    <div style="display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                        <div id="card-view-avatar-${d.id}" 
                             style="width: 22px; height: 22px; border-radius: 50%; background: #7c3aed; color: #ffffff; font-size: 10.5px; font-weight: 800; display: flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(124,58,237,0.3); flex-shrink: 0;" 
                             title="${escapeHtml(d.assignee_name || 'Unassigned')}">
                            ${escapeHtml(initial)}
                        </div>
                        <div id="card-view-date-${d.id}" style="display: ${formattedDate ? 'inline-flex' : 'none'}; align-items: center; gap: 3px; font-size: 10.5px; font-weight: 600; color: var(--text-card-sub);" title="Due ${escapeHtml(formattedDate)}">
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <span>${escapeHtml(formattedDate)}</span>
                        </div>
                        ${d.designer_deadline ? `
                        <div id="card-view-des-date-${d.id}" style="display: inline-flex; align-items: center; gap: 3px; font-size: 10px; font-weight: 800; color: #ec4899; background: rgba(236, 72, 153, 0.1); border: 1px solid rgba(236, 72, 153, 0.25); padding: 1px 5px; border-radius: 4px;" title="Designer Deadline: ${escapeHtml(d.designer_deadline_formatted || d.designer_deadline)}">
                            <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <span>Des: ${escapeHtml(d.designer_deadline_formatted ? d.designer_deadline_formatted.substring(0, 6) : 'Des')}</span>
                        </div>
                        ` : ''}
                        <div id="card-view-work-badge-${d.id}" style="display: ${hasCardFiles ? 'inline-flex' : 'none'}; align-items: center; gap: 3px; font-size: 10px; font-weight: 700; color: #10b981; background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.2); padding: 1px 5px; border-radius: 4px;" title="${cardFiles.length} deliverable file(s) uploaded">
                            <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                            <span>Work (<span id="card-view-work-count-${d.id}">${cardFiles.length}</span>)</span>
                        </div>
                        ${totalRefs > 0 ? `
                        <div onclick="event.stopPropagation(); openCampaignDetailsModal(${d.id})" 
                             style="display: inline-flex; align-items: center; gap: 3px; font-size: 10px; font-weight: 700; color: #0284c7; background: rgba(2, 132, 199, 0.08); border: 1px solid rgba(2, 132, 199, 0.2); padding: 1px 5px; border-radius: 4px; cursor: pointer; transition: all 0.15s;" 
                             onmouseover="this.style.background='rgba(2, 132, 199, 0.18)'; this.style.borderColor='#0284c7';" 
                             onmouseout="this.style.background='rgba(2, 132, 199, 0.08)'; this.style.borderColor='rgba(2, 132, 199, 0.2)';"
                             title="Click to view all ${totalRefs} reference(s)">
                            <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
                            <span>Ref (${totalRefs})</span>
                        </div>
                        ` : ''}
                    </div>
                    <div style="display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;">
                        <svg id="card-view-prio-${d.id}" width="12" height="12" fill="${prioColor}" viewBox="0 0 16 16" title="${escapeHtml(prio)}">
                            <path d="M2 2a2 2 0 0 1 2-2h8a2 2 0 0 1 2 2v13.5a.5.5 0 0 1-.777.416L8 13.101l-5.223 2.815A.5.5 0 0 1 2 15.5V2z"/>
                        </svg>
                        <svg width="12" height="12" fill="none" stroke="var(--text-card-sub)" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-7 7a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 12V7a4 4 0 014-4z"/>
                        </svg>
                    </div>
                </div>
            </div>

            ${canEdit ? `
            {{-- Expanded Inline Editor --}}
            <div class="kanban-card-editor" id="kanban-card-editor-${d.id}" style="display: none;" onclick="event.stopPropagation()">
                <form onsubmit="submitInlineCardEdit(event, ${d.id})">
                    {{-- Top Header: Stage on top very small --}}
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 8px;">
                        <div style="display: inline-flex; align-items: center; gap: 5px; flex-wrap: wrap;">
                            <span style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--text-card-sub); background: var(--bg-column); border: 1px solid var(--border-card); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center;">
                                ${escapeHtml(d.post_type || 'Outlines')}
                            </span>
                            ${!isAssign ? `
                            <span style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--badge-blue-text, #93c5fd); background: var(--badge-blue-bg, rgba(59,130,246,0.18)); border: 1px solid var(--badge-blue-border, rgba(147,197,253,0.35)); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center;">
                                ${escapeHtml(stageDisplay)}
                            </span>
                            ` : ''}
                            {{-- Revision Count Badge --}}
                            <span id="card-editor-revision-badge-${d.id}" 
                                  style="font-size: 8.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.02em; color: #ef4444; background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.35); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: ${hasRevs ? 'inline-flex' : 'none'}; align-items: center; gap: 3px;"
                                  title="${escapeHtml(revMsg ? ('Revision: ' + revMsg) : ('Revisions: ' + (revCount || 1)))}">
                                <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                <span>REV: <span id="card-editor-revision-num-${d.id}">${revCount || 1}</span></span>
                            </span>
                        </div>
                        <span id="card-editor-assignee-badge-${d.id}" 
                              class="card-assignee-badge ${hasAssignee ? 'is-assigned' : 'is-unassigned'}"
                              style="font-size: 10px; font-weight: 600; color: ${badgeColor}; background: ${badgeBg}; border: ${badgeBorder}; padding: 1px 6px; border-radius: 5px; max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            ${escapeHtml(assigneeDisplay)}
                        </span>
                    </div>

                    {{-- Row 1: Title Input (clean, full-width) --}}
                    <div style="margin-bottom: 8px;">
                        <input type="text" 
                               name="task_title" 
                               id="card-input-title-${d.id}"
                               value="${escapeHtml(d.title)}"
                               placeholder="Task Name…" 
                               required
                               autocomplete="off"
                               style="width: 100%; border: none; background: transparent; font-size: 13.5px; font-weight: 700; color: var(--text-card-title); outline: none; padding: 2px 0;"
                               onkeydown="if(event.key === 'Enter') { event.preventDefault(); submitInlineCardEdit(event, ${d.id}); } else if(event.key === 'Escape') { toggleCardEditor(${d.id}, false); }">
                    </div>

                    {{-- Revision Request Message Banner in Card Editor --}}
                    <div id="card-editor-revision-box-${d.id}" 
                         style="display: ${revMsg ? 'block' : 'none'}; margin-bottom: 10px; padding: 8px 10px; border-radius: 8px; background: rgba(239, 68, 68, 0.08); border: 1.5px solid rgba(239, 68, 68, 0.3);">
                        <div style="display: flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 800; color: #ef4444; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 3px;">
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span>Revision Message (<span id="card-editor-revision-box-num-${d.id}">Round ${revCount || 1}</span>)</span>
                        </div>
                        <div id="card-editor-revision-text-${d.id}" style="font-size: 11.5px; font-weight: 500; color: var(--color-text-primary); line-height: 1.4; word-break: break-word;">
                            ${escapeHtml(revMsg)}
                        </div>
                    </div>

                    {{-- Hidden post_type input (locked once set) --}}
                    <input type="hidden" name="post_type" id="card-input-post-type-${d.id}" value="${escapeHtml(d.post_type || '')}">

                    <div style="display: flex; flex-direction: column; gap: 6px; padding-top: 6px; border-top: 1px dashed var(--color-border-primary);">
                        {{-- Assignee --}}
                        <div style="display: flex; align-items: center; gap: 6px;">
                            <svg width="13" height="13" fill="none" stroke="var(--color-text-secondary)" viewBox="0 0 24 24" style="flex-shrink:0;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                            </svg>
                            ${(canReassignThis || !hasAssignee) ? `
                            <select name="writer_id" 
                                    id="card-input-writer-${d.id}"
                                    data-original-writer-id="${d.writer_id || d.designer_id || ''}"
                                    onchange="handleCardAssigneeChange(${d.id})"
                                    style="width: 100%; border: none; background: transparent; font-size: 11.5px; font-weight: 600; color: var(--color-text-secondary); cursor: pointer; outline: none; padding: 2px 0;">
                                ${assigneeOptions}
                            </select>
                            ${(canReassignThis && (d.writer_id || d.designer_id)) ? `
                            <button type="button" 
                                    onclick="event.stopPropagation(); openCampaignReassignModal(${d.id})" 
                                    style="background: rgba(59,130,246,0.1); border: 1px solid rgba(59,130,246,0.25); color: #3b82f6; padding: 2px 7px; border-radius: 5px; font-size: 10px; font-weight: 700; cursor: pointer; flex-shrink: 0; white-space: nowrap;" 
                                    title="Reassign deliverable with reason">
                                Reassign
                            </button>
                            ` : ''}
                            ` : `
                            <span style="font-size: 11.5px; font-weight: 600; color: var(--color-text-primary); padding: 2px 0; width: 100%;">
                                ${escapeHtml(d.assignee_name || 'Unassigned')}
                            </span>
                            <input type="hidden" name="writer_id" id="card-input-writer-${d.id}" value="${d.writer_id || d.designer_id || ''}">
                            `}
                        </div>

                        {{-- Reassignment Reason (Shown when changing assignee inline) --}}
                        <div id="card-reassign-reason-row-${d.id}" style="display: none; align-items: center; gap: 6px; padding: 5px 8px; border-radius: 6px; background: rgba(59, 130, 246, 0.08); border: 1px dashed rgba(59, 130, 246, 0.35); margin-top: 2px;">
                            <svg width="12" height="12" fill="none" stroke="#3b82f6" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            <input type="text" 
                                   id="card-input-reassign-reason-${d.id}" 
                                   placeholder="Reason for reassigning (e.g. Workload, leave)…" 
                                   style="width: 100%; border: none; background: transparent; font-size: 11px; font-weight: 500; color: var(--color-text-primary); outline: none;">
                        </div>

                        {{-- Approver (hidden in To Do stage, shown in In Progress / Approval / Done) --}}
                        <div id="card-editor-approver-row-${d.id}" style="display: ${isColToDo ? 'none' : 'flex'}; align-items: center; gap: 8px;">
                            <svg width="13" height="13" fill="none" stroke="var(--color-text-secondary)" viewBox="0 0 24 24" style="flex-shrink:0;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                            </svg>
                            <select name="approver_id" 
                                    id="card-input-approver-${d.id}"
                                    onchange="handleCardApproverChange(${d.id})"
                                    style="width: 100%; border: none; background: transparent; font-size: 11.5px; font-weight: 600; color: var(--color-text-secondary); cursor: pointer; outline: none; padding: 2px 0;">
                                ${approverOptions}
                            </select>
                        </div>

                        {{-- Deadline --}}
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <svg width="13" height="13" fill="none" stroke="var(--color-text-secondary)" viewBox="0 0 24 24" style="flex-shrink:0;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                            </svg>
                            <input type="date" 
                                   name="deadline" 
                                   id="card-input-deadline-${d.id}"
                                   value="${rawDate}"
                                   placeholder="Add dates…"
                                   style="width: 100%; border: none; background: transparent; font-size: 11.5px; font-weight: 600; color: var(--color-text-secondary); cursor: pointer; outline: none; padding: 2px 0;">
                        </div>

                        {{-- Priority --}}
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <svg width="13" height="13" fill="none" stroke="var(--color-text-secondary)" viewBox="0 0 24 24" style="flex-shrink:0;">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21v-4m0 0V5a2 2 0 012-2h6.5l1 1H21l-3 6 3 6h-8.5l-1-1H5a2 2 0 00-2 2zm9-13.5V9"/>
                            </svg>
                            <select name="priority" 
                                    id="card-input-priority-${d.id}"
                                    style="width: 100%; border: none; background: transparent; font-size: 11.5px; font-weight: 600; color: var(--color-text-secondary); cursor: pointer; outline: none; padding: 2px 0;">
                                <option value="Medium" style="background: var(--color-bg-primary); color: var(--color-text-primary);" ${d.priority === 'Medium' ? 'selected' : ''}>Add priority (Medium)</option>
                                <option value="High Priority" style="background: var(--color-bg-primary); color: var(--color-text-primary);" ${(d.priority === 'High Priority' || d.priority === 'High') ? 'selected' : ''}>High Priority</option>
                                <option value="Urgent" style="background: var(--color-bg-primary); color: var(--color-text-primary);" ${d.priority === 'Urgent' ? 'selected' : ''}>Urgent</option>
                                <option value="Low" style="background: var(--color-bg-primary); color: var(--color-text-primary);" ${d.priority === 'Low' ? 'selected' : ''}>Low</option>
                            </select>
                        </div>
                    </div>

                    ${referencesHtml}
                    ${uploadedWorkHtml}

                    {{-- Footer actions: Details on left, Cancel & Save on right (All buttons at the bottom) --}}
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--color-border-primary);">
                        <button type="button" 
                                onclick="event.stopPropagation(); toggleCardEditor(${d.id}, false); openCampaignDetailsModal(${d.id})"
                                style="background: transparent; border: none; font-size: 11px; font-weight: 600; color: #3b82f6; cursor: pointer; padding: 3px 4px; display: inline-flex; align-items: center; gap: 3px;"
                                title="View brief and references">
                            <span>Details</span>
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                        </button>
                        <div style="display: inline-flex; align-items: center; gap: 8px;">
                            <button type="button" 
                                    onclick="event.stopPropagation(); toggleCardEditor(${d.id}, false)"
                                    style="background: transparent; border: none; font-size: 11.5px; font-weight: 700; color: var(--color-text-secondary); cursor: pointer; padding: 4px 8px; border-radius: 6px;">
                                Cancel
                            </button>
                            <button type="submit" 
                                    id="card-btn-save-${d.id}"
                                    class="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-bold rounded-md bg-slate-200 dark:bg-slate-700 text-slate-800 dark:text-slate-100 hover:bg-slate-300 dark:hover:bg-slate-600 transition-colors border-0 cursor-pointer">
                                <span>Save</span>
                                <span style="font-size: 11px; opacity: 0.7;">↵</span>
                            </button>
                        </div>
                    </div>
                </form>
            </div>
            ` : `
            {{-- Expanded Read-only Details (Anyone can expand and see details) --}}
            <div class="kanban-card-editor" id="kanban-card-editor-${d.id}" style="display: none;" onclick="event.stopPropagation()">
                <div>
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-bottom: 8px;">
                        <div style="display: inline-flex; align-items: center; gap: 4px; flex-wrap: wrap;">
                            <span style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--color-text-secondary); background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary); padding: 1px 4px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center;">
                                ${escapeHtml(d.post_type || 'Outlines')}
                            </span>
                            ${!isAssign ? `
                            <span style="font-size: 8.5px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.02em; color: var(--badge-blue-text, #93c5fd); background: var(--badge-blue-bg, rgba(59,130,246,0.18)); border: 1px solid var(--badge-blue-border, rgba(147,197,253,0.35)); padding: 1px 4px; border-radius: 4px; line-height: 1.2; display: inline-flex; align-items: center;">
                                ${escapeHtml(stageDisplay)}
                            </span>
                            ` : ''}
                            {{-- Revision Count Badge --}}
                            <span id="card-readonly-revision-badge-${d.id}" 
                                  style="font-size: 8.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.02em; color: #ef4444; background: rgba(239, 68, 68, 0.12); border: 1px solid rgba(239, 68, 68, 0.35); padding: 1px 5px; border-radius: 4px; line-height: 1.2; display: ${hasRevs ? 'inline-flex' : 'none'}; align-items: center; gap: 3px;"
                                  title="${escapeHtml(revMsg ? ('Revision: ' + revMsg) : ('Revisions: ' + (revCount || 1)))}">
                                <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                                <span>Rev: <span id="card-readonly-revision-num-${d.id}">${revCount || 1}</span></span>
                            </span>
                        </div>
                        <span id="card-readonly-assignee-badge-${d.id}" 
                              class="card-assignee-badge ${hasAssignee ? 'is-assigned' : 'is-unassigned'}"
                              style="font-size: 10px; font-weight: 700; color: ${badgeColor}; background: ${badgeBg}; border: ${badgeBorder}; padding: 1px 6px; border-radius: 5px; max-width: 130px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                            ${escapeHtml(assigneeDisplay)}
                        </span>
                    </div>

                    <div style="margin-bottom: 8px;">
                        <h4 style="margin: 0; font-size: 13.5px; font-weight: 700; color: var(--color-text-primary); line-height: 1.35; letter-spacing: -0.01em;">
                            ${escapeHtml(d.title)}
                        </h4>
                    </div>

                    {{-- Revision Request Message Banner in Read-only View --}}
                    <div id="card-readonly-revision-box-${d.id}" 
                         style="display: ${revMsg ? 'block' : 'none'}; margin-bottom: 10px; padding: 8px 10px; border-radius: 8px; background: rgba(239, 68, 68, 0.08); border: 1.5px solid rgba(239, 68, 68, 0.3);">
                        <div style="display: flex; align-items: center; gap: 4px; font-size: 10.5px; font-weight: 800; color: #ef4444; text-transform: uppercase; letter-spacing: 0.03em; margin-bottom: 3px;">
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                            <span>Revision Message (<span id="card-readonly-revision-box-num-${d.id}">Round ${revCount || 1}</span>)</span>
                        </div>
                        <div id="card-readonly-revision-text-${d.id}" style="font-size: 11.5px; font-weight: 500; color: var(--color-text-primary); line-height: 1.4; word-break: break-word;">
                            ${escapeHtml(revMsg)}
                        </div>
                    </div>

                    <div style="display: flex; flex-direction: column; gap: 7px; padding-top: 8px; border-top: 1px dashed var(--color-border-primary);">
                        <div id="card-readonly-revisions-row-${d.id}" style="display: ${hasRevs ? 'flex' : 'none'}; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                                <span>Revisions</span>
                            </span>
                            <span style="font-weight: 700; color: #ef4444; background: rgba(239, 68, 68, 0.1); border: 1px solid rgba(239, 68, 68, 0.25); padding: 1px 6px; border-radius: 4px; font-size: 10.5px;">
                                <span id="card-readonly-revisions-total-${d.id}">${revCount || 1}</span> round(s)
                            </span>
                        </div>
                        <div style="display: flex; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                                <span>Assignee</span>
                            </span>
                            <span id="card-readonly-assignee-name-${d.id}" style="font-weight: 600; color: var(--color-text-primary);">
                                ${escapeHtml(d.assignee_name || 'Unassigned')}
                            </span>
                        </div>

                        {{-- Approver (hidden in To Do stage, shown in In Progress / Approval / Done) --}}
                        <div id="card-view-approver-row-${d.id}" style="display: ${isColToDo ? 'none' : 'flex'}; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                                <span id="card-view-approver-label-${d.id}">Approver</span>
                            </span>
                            <span id="card-view-approver-name-${d.id}" style="font-weight: 600; color: ${d.approver_name ? 'var(--color-text-primary)' : 'var(--color-text-secondary)'};">
                                ${escapeHtml(d.approver_name || 'Unassigned')}
                            </span>
                        </div>

                        {{-- Further Approver (hidden in To Do stage, shown if deliverable has a further approver) --}}
                        <div id="card-view-further-approver-row-${d.id}" style="display: ${(isColToDo || (!d.further_approver_name && !d.further_approver_id)) ? 'none' : 'flex'}; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                                <span>Further Approver</span>
                            </span>
                            <span id="card-view-further-approver-name-${d.id}" style="font-weight: 600; color: var(--color-text-primary);">
                                ${escapeHtml(d.further_approver_name || '')}
                            </span>
                        </div>

                        <div style="display: flex; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                                <span>Due Date</span>
                            </span>
                            <span style="font-weight: 600; color: var(--color-text-primary);">
                                ${escapeHtml(formattedDate || 'No deadline')}
                            </span>
                        </div>

                        <div style="display: flex; align-items: center; justify-content: space-between; font-size: 11.5px;">
                            <span style="display: inline-flex; align-items: center; gap: 6px; color: var(--color-text-secondary); font-weight: 500;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21v-4m0 0V5a2 2 0 012-2h6.5l1 1H21l-3 6 3 6h-8.5l-1-1H5a2 2 0 00-2 2zm9-13.5V9"/></svg>
                                <span>Priority</span>
                            </span>
                            <span style="font-weight: 700; color: ${prioColor}; display: inline-flex; align-items: center; gap: 4px;">
                                <span style="display: inline-block; width: 6px; height: 6px; border-radius: 50%; background: ${prioColor};"></span>
                                <span>${escapeHtml(prio)}</span>
                            </span>
                        </div>
                    </div>

                    ${referencesHtml}
                    ${uploadedWorkHtml}

                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px; padding-top: 8px; border-top: 1px solid var(--color-border-primary);">
                        <button type="button" 
                                onclick="event.stopPropagation(); toggleCardEditor(${d.id}, false); openCampaignDetailsModal(${d.id})"
                                style="background: transparent; border: none; font-size: 11px; font-weight: 600; color: #3b82f6; cursor: pointer; padding: 3px 4px; display: inline-flex; align-items: center; gap: 3px;"
                                title="View brief and references">
                            <span>Details</span>
                            <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
                        </button>
                        <button type="button" 
                                onclick="event.stopPropagation(); toggleCardEditor(${d.id}, false)"
                                style="background: transparent; border: 1px solid var(--color-border-primary); font-size: 11.5px; font-weight: 600; color: var(--color-text-secondary); cursor: pointer; padding: 3px 9px; border-radius: 6px;">
                            Close
                        </button>
                    </div>
                </div>
            </div>
            `}
        </div>
    `;

    container.insertAdjacentHTML('afterbegin', cardHtml);
}

function getFilenameFromUrl(url) {
    if (!url) return 'file';
    try {
        const clean = String(url).split('?')[0].split('#')[0];
        const parts = clean.split('/');
        return decodeURIComponent(parts[parts.length - 1]) || 'file';
    } catch (e) {
        return 'file';
    }
}

function getFileExt(filename) {
    if (!filename) return '';
    const parts = filename.split('.');
    return parts.length > 1 ? parts.pop().toLowerCase() : '';
}

function formatDateDisplay(dStr) {
    if (!dStr) return '';
    try {
        const d = new Date(dStr);
        if (isNaN(d.getTime())) return dStr;
        return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    } catch (e) {
        return dStr;
    }
}

function formatDateTimeDisplay(dStr) {
    if (!dStr) return '';
    try {
        const d = new Date(dStr);
        if (isNaN(d.getTime())) return dStr;
        return d.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' }) + ' ' + 
               d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: true });
    } catch (e) {
        return dStr;
    }
}

function extractRevisionsHistory(data, existingTask) {
    if (!data) return existingTask?.revisions_history || [];
    const list = data.revisions_history || data.revisionsHistory;
    if (Array.isArray(list) && list.length > 0) {
        return list.map((r, idx) => ({
            round: r.round !== undefined ? Number(r.round) : (list.length - idx),
            user_name: r.user?.name || r.user_name || 'Approver',
            instructions: r.instructions || '',
            stage: r.stage_at_revision || r.stage || 'Approval Stage',
            image_path: r.image_path ? (r.image_path.startsWith('http') || r.image_path.startsWith('/') ? r.image_path : `/storage/${r.image_path}`) : null,
            revision_deadline: r.revision_deadline ? formatDateDisplay(r.revision_deadline) : null,
            date: r.date || (r.created_at ? formatDateTimeDisplay(r.created_at) : ''),
            created_at: r.created_at,
            fixed_at: r.fixed_at ? formatDateTimeDisplay(r.fixed_at) : null,
            fixed_by_user_name: r.fixed_by_user?.name || r.fixedByUser?.name || r.fixed_by_user_name || null
        }));
    }
    const fallbackInstructions = data.revision_instructions || existingTask?.revision_instructions;
    if (fallbackInstructions) {
        return [{
            round: Number(data.revisions || existingTask?.revisions || 1),
            user_name: data.approver?.name || data.approver_name || existingTask?.approver_name || 'Approver',
            instructions: fallbackInstructions,
            stage: 'Approval Stage',
            image_path: null,
            revision_deadline: null,
            date: data.updated_at ? (typeof formatDateTimeDisplay === 'function' ? formatDateTimeDisplay(data.updated_at) : '') : '',
            created_at: data.updated_at || null,
            fixed_at: null,
            fixed_by_user_name: null
        }];
    }
    return existingTask?.revisions_history || [];
}

function extractApprovalsHistory(data, existingTask) {
    if (!data) return existingTask?.approvals_history || [];
    const list = data.approvals_history || data.approvalsHistory;
    if (Array.isArray(list) && list.length > 0) {
        return list.map(a => ({
            user_name: a.user?.name || a.user_name || 'Team Member',
            stage: a.stage || 'Approval Stage',
            notes: a.notes || '',
            date: a.date || (a.created_at ? formatDateTimeDisplay(a.created_at) : ''),
            created_at: a.created_at
        }));
    }
    return existingTask?.approvals_history || [];
}

function extractReassignmentsHistory(data, existingTask) {
    if (!data) return existingTask?.reassignments_history || [];
    const list = data.reassignments_history || data.reassignmentsHistory;
    if (Array.isArray(list) && list.length > 0) {
        return list.map(re => ({
            id: re.id,
            role: re.role || 'writer',
            from_user_name: re.from_user?.name || re.fromUser?.name || re.from_user_name || 'Unassigned',
            to_user_name: re.to_user?.name || re.toUser?.name || re.to_user_name || 'Unknown',
            reassigned_by_name: re.reassigned_by?.name || re.reassignedBy?.name || re.reassigned_by_name || 'Manager',
            reason: re.reason || '',
            date: re.date || (re.created_at ? formatDateTimeDisplay(re.created_at) : ''),
            created_at: re.created_at
        }));
    }
    return existingTask?.reassignments_history || [];
}

function extractReferenceFiles(data) {
    if (!data) return [];
    if (data.reference_files_list && Array.isArray(data.reference_files_list)) {
        return data.reference_files_list;
    }
    if (data.reference_file) {
        if (typeof data.reference_file === 'string' && data.reference_file.startsWith('[')) {
            try { return JSON.parse(data.reference_file); } catch(e) { return [data.reference_file]; }
        } else if (Array.isArray(data.reference_file)) {
            return data.reference_file;
        } else if (typeof data.reference_file === 'string' && data.reference_file.trim()) {
            return [data.reference_file.trim()];
        }
    }
    return [];
}

function extractReferenceUrls(data) {
    if (!data) return [];
    if (data.reference_urls_list && Array.isArray(data.reference_urls_list)) {
        return data.reference_urls_list;
    }
    if (data.reference) {
        if (typeof data.reference === 'string' && data.reference.startsWith('[')) {
            try { return JSON.parse(data.reference); } catch(e) { return [data.reference]; }
        } else if (Array.isArray(data.reference)) {
            return data.reference;
        } else if (typeof data.reference === 'string' && data.reference.trim()) {
            return data.reference.split(/[\r\n,]+/).map(s => s.trim()).filter(Boolean);
        }
    }
    return [];
}

function extractArtworkFiles(data) {
    if (!data) return [];
    if (data.final_designs_list && Array.isArray(data.final_designs_list)) {
        return data.final_designs_list;
    }
    if (data.final_designs) {
        if (typeof data.final_designs === 'string' && data.final_designs.startsWith('[')) {
            try { return JSON.parse(data.final_designs); } catch(e) { return [data.final_designs]; }
        } else if (Array.isArray(data.final_designs)) {
            return data.final_designs;
        } else if (typeof data.final_designs === 'string' && data.final_designs.trim()) {
            return [data.final_designs.trim()];
        }
    }
    return [];
}

function extractArtworkUrls(data) {
    if (!data) return [];
    if (data.final_designs_urls_list && Array.isArray(data.final_designs_urls_list)) {
        return data.final_designs_urls_list;
    }
    if (data.final_designs_link) {
        if (typeof data.final_designs_link === 'string' && data.final_designs_link.startsWith('[')) {
            try { return JSON.parse(data.final_designs_link); } catch(e) { return [data.final_designs_link]; }
        } else if (Array.isArray(data.final_designs_link)) {
            return data.final_designs_link;
        } else if (typeof data.final_designs_link === 'string' && data.final_designs_link.trim()) {
            return data.final_designs_link.split(/[\r\n,]+/).map(s => s.trim()).filter(Boolean);
        }
    }
    return [];
}

function copyReferenceUrlToClipboard(url, btn) {
    if (!navigator.clipboard) {
        prompt('Copy reference URL:', url);
        return;
    }
    navigator.clipboard.writeText(url).then(() => {
        const origText = btn.innerHTML;
        btn.innerHTML = 'Copied!';
        setTimeout(() => {
            btn.innerHTML = origText;
        }, 1500);
    }).catch(err => {
        prompt('Copy reference URL:', url);
    });
}

async function openCampaignDetailsModal(taskId) {
    const modal = document.getElementById('campaignDetailsModalOverlay');
    if (!modal) return;

    window.currentCampaignHistoryTab = null;
    modal.dataset.currentTaskId = taskId;
    modal.style.display = 'flex';
    document.body.style.overflow = 'hidden';

    // Update URL hash without scrolling
    if (window.location.hash !== '#deliverable-' + taskId) {
        history.pushState({ taskId: taskId }, '', '#deliverable-' + taskId);
    }

    let task = campaignDeliverablesData[taskId] || null;
    if (task) {
        renderCampaignDetailsModalContent(task);
    } else {
        renderCampaignDetailsModalLoading(taskId);
    }

    try {
        const res = await fetch(`/deliverables/${taskId}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (res.ok) {
            const freshData = await res.json();
            campaignDeliverablesData[taskId] = {
                id: freshData.id,
                title: freshData.title || task?.title || '',
                post_type: freshData.post_type || task?.post_type || 'Outlines',
                status: freshData.status || task?.status || 'To Do',
                priority: freshData.priority || task?.priority || 'Medium',
                deadline: freshData.deadline || task?.deadline || null,
                deadline_formatted: freshData.deadline ? formatDateDisplay(freshData.deadline) : (task?.deadline_formatted || null),
                concept: freshData.concept || task?.concept || '',
                caption: freshData.caption || task?.caption || '',
                post_copy: freshData.post_copy || freshData.subtask_copy || task?.post_copy || '',
                notes: freshData.notes || task?.notes || '',
                description: freshData.description || task?.description || '',
                reference_files_list: extractReferenceFiles(freshData),
                reference_urls_list: extractReferenceUrls(freshData),
                final_designs_list: extractArtworkFiles(freshData),
                final_designs_urls_list: extractArtworkUrls(freshData),
                has_artwork: Boolean(freshData.has_artwork || freshData.final_designs || (freshData.final_designs_list && freshData.final_designs_list.length > 0)),
                writer_id: freshData.writer_id || task?.writer_id || null,
                designer_id: freshData.designer_id || task?.designer_id || null,
                created_by: freshData.created_by || freshData.effective_creator_id || task?.created_by || null,
                assignee_name: freshData.writer?.name || freshData.designer?.name || task?.assignee_name || 'Unassigned',
                approver_name: freshData.approver?.name || task?.approver_name || null,
                created_at_formatted: freshData.created_at ? formatDateDisplay(freshData.created_at) : (task?.created_at_formatted || null),
                revisions: freshData.revisions !== undefined ? Number(freshData.revisions) : (task?.revisions ?? 0),
                revision_instructions: freshData.revision_instructions || task?.revision_instructions || '',
                revision_deadline: freshData.revision_deadline ? formatDateDisplay(freshData.revision_deadline) : (task?.revision_deadline || null),
                revisions_history: extractRevisionsHistory(freshData, task),
                approvals_history: extractApprovalsHistory(freshData, task),
                reassignments_history: extractReassignmentsHistory(freshData, task)
            };
            if (modal.style.display !== 'none' && modal.dataset.currentTaskId == taskId) {
                renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
            }
        }
    } catch (err) {
        console.warn('Could not refresh deliverable details from server:', err);
    }
}

function closeCampaignDetailsModal() {
    const modal = document.getElementById('campaignDetailsModalOverlay');
    if (modal) {
        modal.style.display = 'none';
        modal.dataset.currentTaskId = '';
        document.body.style.overflow = '';
    }
    if (window.location.hash && window.location.hash.startsWith('#deliverable-')) {
        history.pushState(null, '', window.location.pathname + window.location.search);
    }
}

window.addEventListener('popstate', function() {
    const hash = window.location.hash;
    if (hash && hash.startsWith('#deliverable-')) {
        const taskId = hash.replace('#deliverable-', '');
        if (taskId) {
            openCampaignDetailsModal(taskId);
        }
    } else {
        const modal = document.getElementById('campaignDetailsModalOverlay');
        if (modal && modal.style.display !== 'none') {
            modal.style.display = 'none';
            modal.dataset.currentTaskId = '';
            document.body.style.overflow = '';
        }
    }
});

document.addEventListener('DOMContentLoaded', function() {
    const hash = window.location.hash;
    if (hash && hash.startsWith('#deliverable-')) {
        const taskId = hash.replace('#deliverable-', '');
        if (taskId) {
            setTimeout(() => {
                openCampaignDetailsModal(taskId);
            }, 120);
        }
    }
});

function renderCampaignDetailsModalLoading(taskId) {
    const idEl = document.getElementById('campaignModalIdBadge');
    if (idEl) idEl.textContent = taskId ? '#' + taskId : '#...';

    const titleEl = document.getElementById('campaignModalTitle');
    if (titleEl) {
        titleEl.textContent = 'Loading Deliverable Details…';
        titleEl.title = 'Loading Deliverable Details…';
    }

    const body = document.getElementById('campaignModalBody');
    if (body) {
        body.innerHTML = `
            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 80px 20px; color: var(--color-text-secondary); gap: 14px;">
                <svg width="36" height="36" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation: spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke-width="3" stroke-dasharray="32" stroke-linecap="round"/></svg>
                <div style="font-size: 14px; font-weight: 700; color: var(--color-text-primary);">Loading deliverable details…</div>
                <div style="font-size: 12px; color: var(--color-text-secondary);">Fetching brief, references, revision cycles, and stage history.</div>
            </div>
        `;
    }
}

function renderCampaignDetailsModalContent(task) {
    if (!task) return;

    const idEl = document.getElementById('campaignModalIdBadge');
    if (idEl) idEl.textContent = '#' + task.id;

    const titleEl = document.getElementById('campaignModalTitle');
    if (titleEl) {
        titleEl.textContent = task.title || 'Untitled Deliverable';
        titleEl.title = task.title || 'Untitled Deliverable';
    }

    const ptEl = document.getElementById('campaignModalPostTypeBadge');
    if (ptEl) ptEl.textContent = task.post_type || 'Outlines';

    const stEl = document.getElementById('campaignModalStatusBadge');
    if (stEl) {
        stEl.textContent = task.status || 'To Do';
        const stLower = (task.status || '').toLowerCase().trim();
        if (['done', 'completed', 'complete'].includes(stLower)) {
            stEl.style.color = '#10b981';
            stEl.style.background = 'rgba(16, 185, 129, 0.1)';
            stEl.style.borderColor = 'rgba(16, 185, 129, 0.3)';
        } else if (['approval stage', 'approval', 'review', 'under review'].includes(stLower)) {
            stEl.style.color = '#f59e0b';
            stEl.style.background = 'rgba(245, 158, 11, 0.1)';
            stEl.style.borderColor = 'rgba(245, 158, 11, 0.3)';
        } else if (['in progress', 'on hold'].includes(stLower)) {
            stEl.style.color = '#6366f1';
            stEl.style.background = 'rgba(99, 102, 241, 0.1)';
            stEl.style.borderColor = 'rgba(99, 102, 241, 0.3)';
        } else {
            stEl.style.color = 'var(--color-text-secondary)';
            stEl.style.background = 'var(--color-bg-secondary)';
            stEl.style.borderColor = 'var(--color-border-primary)';
        }
    }

    const prio = task.priority || 'Medium';
    const prioDot = document.getElementById('campaignModalPriorityDot');
    const prioText = document.getElementById('campaignModalPriorityText');
    const prioBadge = document.getElementById('campaignModalPriorityBadge');
    if (prioText) prioText.textContent = prio;
    const prioColor = (prio === 'High Priority' || prio === 'Urgent' || prio === 'High') ? '#ef4444' : (prio === 'Low' ? '#64748b' : '#10b981');
    if (prioDot) prioDot.style.background = prioColor;
    if (prioBadge) {
        prioBadge.style.color = prioColor;
        prioBadge.style.borderColor = prioColor + '40';
        prioBadge.style.background = prioColor + '15';
    }

    const asEl = document.getElementById('campaignModalAssignee');
    if (asEl) asEl.textContent = task.assignee_name || 'Unassigned';

    const apEl = document.getElementById('campaignModalApprover');
    if (apEl) apEl.textContent = task.approver_name || 'Unassigned';

    const dlEl = document.getElementById('campaignModalDeadline');
    if (dlEl) dlEl.textContent = task.deadline_formatted || 'No deadline';

    const ftEl = document.getElementById('campaignModalFooterMeta');
    if (ftEl) {
        let metaParts = [`Deliverable #${task.id}`];
        if (task.created_at_formatted) metaParts.push(`Created: ${task.created_at_formatted}`);
        ftEl.textContent = metaParts.join(' • ');
    }

    const body = document.getElementById('campaignModalBody');
    if (!body) return;

    const stLower = (task.status || '').toLowerCase().trim();
    let taskStatusColor = 'var(--color-text-secondary)';
    let taskStatusBg = 'var(--color-bg-secondary)';
    let taskStatusBorder = 'var(--color-border-primary)';
    if (['done', 'completed', 'complete'].includes(stLower)) {
        taskStatusColor = '#10b981';
        taskStatusBg = 'rgba(16, 185, 129, 0.1)';
        taskStatusBorder = 'rgba(16, 185, 129, 0.3)';
    } else if (['approval stage', 'approval', 'review', 'under review'].includes(stLower)) {
        taskStatusColor = '#f59e0b';
        taskStatusBg = 'rgba(245, 158, 11, 0.1)';
        taskStatusBorder = 'rgba(245, 158, 11, 0.3)';
    } else if (['in progress', 'on hold'].includes(stLower)) {
        taskStatusColor = '#6366f1';
        taskStatusBg = 'rgba(99, 102, 241, 0.1)';
        taskStatusBorder = 'rgba(99, 102, 241, 0.3)';
    }

    // 0. Active Revision Notice Banner Construction
    const revCount = Number(task.revisions) || 0;
    const revHistory = Array.isArray(task.revisions_history) ? task.revisions_history : [];
    const hasRevs = revCount > 0 || Boolean(task.revision_instructions) || revHistory.length > 0;
    const latestRev = revHistory.length > 0 ? revHistory[0] : null;
    const latestInstructions = (latestRev && latestRev.instructions) || task.revision_instructions || '';
    const latestRound = (latestRev && latestRev.round !== undefined) ? latestRev.round : (revCount || 1);
    const requestedBy = (latestRev && latestRev.user_name) || task.approver_name || 'Approver';
    const requestedDate = (latestRev && latestRev.date) || '';
    const hasMarkupImage = Boolean(latestRev && latestRev.image_path);

    let revisionBannerHtml = '';
    if (hasRevs && (['in progress', 'progress'].includes(stLower) || latestInstructions)) {
        revisionBannerHtml = `
            <div class="cd-detail-card" style="border-left: 4px solid #ef4444; background: rgba(239, 68, 68, 0.04); border-color: rgba(239, 68, 68, 0.35);">
                <div style="display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; flex-wrap: wrap;">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(239, 68, 68, 0.15); color: #ef4444; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                        </div>
                        <div>
                            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                                <span style="font-size: 13px; font-weight: 800; color: #ef4444; letter-spacing: 0.02em;">
                                    REVISION REQUESTED • ROUND ${latestRound}
                                </span>
                                <span style="font-size: 9.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; background: rgba(239, 68, 68, 0.12); color: #ef4444; border: 1px solid rgba(239, 68, 68, 0.3); padding: 2px 7px; border-radius: 5px;">
                                    Action Required
                                </span>
                            </div>
                            <div style="font-size: 11px; color: var(--color-text-secondary); margin-top: 2px;">
                                Requested by <strong style="color: var(--color-text-primary);">${escapeHtml(requestedBy)}</strong> ${requestedDate ? `• ${escapeHtml(requestedDate)}` : ''}
                            </div>
                        </div>
                    </div>
                    <button type="button" 
                            onclick="switchCampaignHistoryTab('revisions'); const el = document.getElementById('campaignHistoryCard'); if (el) el.scrollIntoView({ behavior: 'smooth' });"
                            style="background: transparent; border: 1px solid rgba(239, 68, 68, 0.3); color: #ef4444; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px;">
                        <span>All Revisions (${revCount || revHistory.length || 1})</span>
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
                    </button>
                </div>

                ${latestInstructions ? `
                    <div style="margin-top: 12px; padding: 12px 14px; background: var(--color-bg-primary); border: 1px solid rgba(239, 68, 68, 0.25); border-radius: 8px; font-size: 13px; line-height: 1.55; color: var(--color-text-primary); white-space: pre-wrap; word-break: break-word;">
                        ${escapeHtml(latestInstructions)}
                    </div>
                ` : `
                    <div style="margin-top: 10px; font-size: 12px; color: var(--color-text-secondary); font-style: italic;">
                        Deliverable was returned to In Progress for revisions by the approver.
                    </div>
                `}

                ${hasMarkupImage ? `
                    <div style="margin-top: 10px;">
                        <button type="button" 
                                onclick="previewDeliverableArtwork('${escapeHtml(latestRev.image_path)}', 'Revision Markup - Round ${latestRound}', '${escapeHtml(latestRev.image_path)}')" 
                                style="background: rgba(59, 130, 246, 0.1); border: 1px solid rgba(59, 130, 246, 0.3); color: #2563eb; font-size: 11.5px; font-weight: 700; padding: 5px 12px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px;">
                            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <span>View Annotated Screenshot / Markup</span>
                        </button>
                    </div>
                ` : ''}
            </div>
        `;
    }

    // 1. Brief Card Construction
    const hasConcept = Boolean(task.concept && String(task.concept).trim());
    const hasCaption = Boolean(task.caption && String(task.caption).trim());
    const hasPostCopy = Boolean(task.post_copy && String(task.post_copy).trim());
    const hasNotes = Boolean(task.notes && String(task.notes).trim() && String(task.notes).trim() !== String(task.concept || '').trim());
    const hasAnyBrief = hasConcept || hasCaption || hasPostCopy || hasNotes;
    const canEditBrief = Boolean(kanbanIsAdmin || (task.created_by && Number(task.created_by) === Number(kanbanCurrentUserId)));

    let briefCardHtml = `
        <div class="cd-detail-card">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border);">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(59, 130, 246, 0.12); color: #2563eb; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <span style="font-size: 13.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-primary);">
                        Deliverable Brief
                    </span>
                </div>
                ${(hasAnyBrief && canEditBrief) ? `
                    <button type="button" 
                            onclick="toggleCampaignBriefEditor(${task.id}, true)"
                            style="background: transparent; border: 1px solid var(--card-border); color: #2563eb; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: all 0.15s;"
                            onmouseover="this.style.borderColor='#2563eb';"
                            onmouseout="this.style.borderColor='var(--card-border)';">
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                        <span>Edit Brief</span>
                    </button>
                ` : ''}
            </div>

            <!-- Read-only View / Actionable Empty State -->
            <div id="campaignBriefView-${task.id}">
    `;

    if (!hasAnyBrief) {
        briefCardHtml += `
            <div style="padding: 22px 20px; background: var(--subcard-bg); border: 1.5px dashed var(--card-border); border-radius: 12px; text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(59, 130, 246, 0.08); color: #2563eb; display: flex; align-items: center; justify-content: center;">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 00-3.375h-1.5A1.125 1.125 0 0113.5 7.125v-1.5a3.375 3.375 0 00-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 00-9-9z"/></svg>
                </div>
                <div style="font-size: 12.5px; font-weight: 500; color: var(--color-text-secondary);">
                    No brief or creative notes have been added yet for this deliverable.
                </div>
                ${canEditBrief ? `<button type="button" 
                        onclick="toggleCampaignBriefEditor(${task.id}, true)"
                        class="cd-btn-primary"
                        style="padding: 6px 14px; font-size: 11.5px; border-radius: 7px; margin-top: 2px;">
                    <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                    <span>+ Add Deliverable Brief</span>
                </button>` : ''}
            </div>
        `;
    } else {
        briefCardHtml += `<div style="display: flex; flex-direction: column; gap: 12px;">`;

        if (hasConcept) {
            const isHtml = /<[a-z][\s\S]*>/i.test(task.concept);
            briefCardHtml += `
                <div class="cd-detail-subcard">
                    <div style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #3b82f6; margin-bottom: 6px;">Concept / Creative Brief</div>
                    <div class="brief-body" style="font-size: 13px; line-height: 1.6; color: var(--color-text-primary); ${isHtml ? '' : 'white-space: pre-wrap;'} word-break: break-word;">
                        ${isHtml ? task.concept : escapeHtml(task.concept)}
                    </div>
                </div>
            `;
        }

        if (hasCaption) {
            const isHtml = /<[a-z][\s\S]*>/i.test(task.caption);
            briefCardHtml += `
                <div class="cd-detail-subcard">
                    <div style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #10b981; margin-bottom: 6px;">Caption</div>
                    <div class="brief-body" style="font-size: 13px; line-height: 1.6; color: var(--color-text-primary); ${isHtml ? '' : 'white-space: pre-wrap;'} word-break: break-word;">
                        ${isHtml ? task.caption : escapeHtml(task.caption)}
                    </div>
                </div>
            `;
        }

        if (hasPostCopy) {
            const isHtml = /<[a-z][\s\S]*>/i.test(task.post_copy);
            briefCardHtml += `
                <div class="cd-detail-subcard">
                    <div style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #8b5cf6; margin-bottom: 6px;">Post Copy</div>
                    <div class="brief-body" style="font-size: 13px; line-height: 1.6; color: var(--color-text-primary); ${isHtml ? '' : 'white-space: pre-wrap;'} word-break: break-word;">
                        ${isHtml ? task.post_copy : escapeHtml(task.post_copy)}
                    </div>
                </div>
            `;
        }

        if (hasNotes) {
            briefCardHtml += `
                <div class="cd-detail-subcard">
                    <div style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #f59e0b; margin-bottom: 6px;">Additional Notes</div>
                    <div class="brief-body" style="font-size: 13px; line-height: 1.6; color: var(--color-text-primary); white-space: pre-wrap; word-break: break-word;">
                        ${escapeHtml(task.notes)}
                    </div>
                </div>
            `;
        }

        briefCardHtml += `</div>`;
    }

    briefCardHtml += `
            </div>

            <!-- Inline Brief Editor (Hidden by default) -->
            <div id="campaignBriefEditor-${task.id}" style="display: none;">
                <form onsubmit="event.preventDefault(); saveCampaignBriefInline(${task.id});" style="display: flex; flex-direction: column; gap: 12px;">
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 6px;">
                            Concept / Creative Brief
                        </label>
                        <textarea id="campaignBriefInputConcept-${task.id}" 
                                  rows="4" 
                                  placeholder="Describe the creative direction, concept or brief requirements…"
                                  style="width: 100%; box-sizing: border-box; background: var(--subcard-bg); border: 1px solid var(--card-border); color: var(--color-text-primary); border-radius: 8px; padding: 10px 12px; font-size: 13px; line-height: 1.5; resize: vertical; outline: none; font-family: inherit;">${escapeHtml(task.concept || '')}</textarea>
                    </div>

                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 6px;">
                            Additional Notes (Optional)
                        </label>
                        <textarea id="campaignBriefInputNotes-${task.id}" 
                                  rows="2" 
                                  placeholder="Extra client notes, reference context, or instructions…"
                                  style="width: 100%; box-sizing: border-box; background: var(--subcard-bg); border: 1px solid var(--card-border); color: var(--color-text-primary); border-radius: 8px; padding: 10px 12px; font-size: 12.5px; line-height: 1.5; resize: vertical; outline: none; font-family: inherit;">${escapeHtml(task.notes || '')}</textarea>
                    </div>

                    <div style="display: flex; align-items: center; justify-content: flex-end; gap: 8px; padding-top: 6px; border-top: 1px solid var(--card-border);">
                        <button type="button" 
                                onclick="toggleCampaignBriefEditor(${task.id}, false)" 
                                class="cd-btn-outline" 
                                style="padding: 6px 14px; font-size: 11.5px;">
                            Cancel
                        </button>
                        <button type="submit" 
                                id="campaignBriefSaveBtn-${task.id}"
                                class="cd-btn-primary" 
                                style="padding: 6px 16px; font-size: 11.5px;">
                            <span>Save Brief</span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    `;

    // 1.5. Deliverable Work & Uploaded Artwork Card Construction
    const artFiles = Array.isArray(task.final_designs_list) ? task.final_designs_list : (task.final_designs ? extractArtworkFiles(task) : []);
    const artUrls = Array.isArray(task.final_designs_urls_list) ? task.final_designs_urls_list : (task.final_designs_link ? extractArtworkUrls(task) : []);
    const totalArtwork = artFiles.length + artUrls.length;
    const assignedId = task.writer_id || task.designer_id || task.coordinator_id || null;
    const isArtworkAssignee = (assignedId && kanbanCurrentUserId == assignedId);
    const pType = (task.post_type || '').toLowerCase().trim();
    const isOutline = (pType === 'outlines' || pType === 'outline');
    const needsDesigner = isOutline && (!task.designer_id || task.approval_stage === 'Coordinator');
    const hasAssignee = !needsDesigner && Boolean(assignedId);

    const canUploadArtwork = hasAssignee
        ? Boolean(kanbanIsAdmin || isArtworkAssignee)
        : Boolean(kanbanIsAdmin || kanbanCanManageDeliverables || (task.created_by && kanbanCurrentUserId == task.created_by));

    let artworkCardHtml = `
        <div class="cd-detail-card" id="campaignArtworkCard-${task.id}">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border);">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(16, 185, 129, 0.12); color: #10b981; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 13.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-primary);">
                            Uploaded Artwork & Deliverable Work
                        </span>
                        ${totalArtwork > 0 ? `
                            <span style="font-size: 10.5px; font-weight: 800; background: rgba(16, 185, 129, 0.12); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.25); padding: 1px 7px; border-radius: 9999px;">
                                ${totalArtwork}
                            </span>
                        ` : ''}
                    </div>
                </div>
                ${canUploadArtwork ? `
                    <label style="cursor: pointer; background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.35); color: #10b981; font-size: 11px; font-weight: 700; padding: 5px 12px; border-radius: 7px; display: inline-flex; align-items: center; gap: 5px; transition: all 0.15s;"
                           onmouseover="this.style.background='rgba(16, 185, 129, 0.2)'; this.style.borderColor='#10b981';"
                           onmouseout="this.style.background='rgba(16, 185, 129, 0.1)'; this.style.borderColor='rgba(16, 185, 129, 0.35)';"
                           onclick="event.stopPropagation()">
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                        <span>+ Upload Work</span>
                        <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${task.id})">
                    </label>
                ` : ''}
            </div>

            <!-- Artwork List or Actionable Empty State -->
            <div id="campaignArtworkView-${task.id}" style="margin-top: 14px;">
    `;

    if (totalArtwork === 0) {
        artworkCardHtml += `
            <div style="padding: 24px 20px; background: var(--subcard-bg); border: 1.5px dashed var(--card-border); border-radius: 12px; text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px;">
                <div style="width: 40px; height: 40px; border-radius: 50%; background: rgba(16, 185, 129, 0.08); color: #10b981; display: flex; align-items: center; justify-content: center;">
                    <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                </div>
                <div style="font-size: 13px; font-weight: 600; color: var(--color-text-primary);">
                    No artwork or deliverable files uploaded yet
                </div>
                <div style="font-size: 12px; font-weight: 500; color: var(--color-text-secondary); max-width: 380px;">
                    Upload the completed creative designs, presentations, or documents so the team and approver can review.
                </div>
                ${canUploadArtwork ? `
                    <label style="cursor: pointer; display: inline-flex; align-items: center; gap: 6px; padding: 7px 16px; border-radius: 8px; background: rgba(16, 185, 129, 0.12); border: 1.5px dashed rgba(16, 185, 129, 0.5); color: #10b981; font-size: 12px; font-weight: 700; transition: all 0.15s ease; margin-top: 4px;"
                           onmouseover="this.style.background='rgba(16, 185, 129, 0.2)'; this.style.borderColor='#10b981';"
                           onmouseout="this.style.background='rgba(16, 185, 129, 0.12)'; this.style.borderColor='rgba(16, 185, 129, 0.5)';"
                           onclick="event.stopPropagation()">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.3"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                        <span>Upload Work (Image or File)</span>
                        <input type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="quickUploadCardFile(event, ${task.id})">
                    </label>
                ` : ''}
            </div>
        `;
    } else {
        artworkCardHtml += `<div style="display: flex; flex-direction: column; gap: 16px;">`;

        if (artFiles.length > 0) {
            artworkCardHtml += `
                <div>
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 8px;">
                        Deliverable Files (${artFiles.length})
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px;">
            `;

            artFiles.forEach((fileUrl, idx) => {
                const fname = getFilenameFromUrl(fileUrl);
                const ext = getFileExt(fname);
                const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);
                const downloadUrl = `/deliverables/${task.id}/download-artwork/${idx}`;

                artworkCardHtml += `
                    <div class="cd-detail-subcard" style="padding: 0; overflow: hidden; display: flex; flex-direction: column; border: 1px solid var(--card-border);">
                `;

                if (isImg) {
                    artworkCardHtml += `
                        <div style="height: 120px; width: 100%; background: #000; overflow: hidden; position: relative; cursor: pointer;"
                             onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(downloadUrl)}')">
                            <img src="${escapeHtml(fileUrl)}" alt="${escapeHtml(fname)}" style="width: 100%; height: 100%; object-fit: cover;">
                            <div style="position: absolute; inset: 0; background: rgba(0,0,0,0.35); opacity: 0; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 11px; font-weight: 700; gap: 4px; transition: opacity 0.15s;"
                                 onmouseover="this.style.opacity='1'"
                                 onmouseout="this.style.opacity='0'">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                <span>Preview Artwork</span>
                            </div>
                        </div>
                    `;
                } else {
                    artworkCardHtml += `
                        <div style="height: 80px; width: 100%; background: rgba(16, 185, 129, 0.08); display: flex; align-items: center; justify-content: center; gap: 8px; color: #10b981; cursor: pointer;"
                             onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(downloadUrl)}')">
                            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                            <span style="font-size: 11px; font-weight: 800; letter-spacing: 0.05em;">${escapeHtml(ext.toUpperCase() || 'FILE')}</span>
                        </div>
                    `;
                }

                artworkCardHtml += `
                        <div style="padding: 10px; display: flex; flex-direction: column; gap: 6px; flex: 1;">
                            <div style="font-size: 11.5px; font-weight: 700; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(fname)}">
                                ${escapeHtml(fname)}
                            </div>
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-top: auto; padding-top: 6px; border-top: 1px solid var(--card-border);">
                                <div style="display: inline-flex; align-items: center; gap: 4px;">
                                    <button type="button" 
                                            onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(downloadUrl)}')" 
                                            style="background: transparent; border: 1px solid var(--card-border); color: #3b82f6; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 5px; cursor: pointer; display: inline-flex; align-items: center; gap: 3px;">
                                        <span>Preview</span>
                                    </button>
                                    <a href="${escapeHtml(downloadUrl)}" download="${escapeHtml(fname)}" 
                                       style="background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.3); color: #10b981; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 3px;"
                                       title="Download file">
                                        <span>Download</span>
                                    </a>
                                </div>
                                ${canUploadArtwork ? `
                                    <button type="button" 
                                            onclick="quickRemoveDeliverableFile(${task.id}, ${idx})" 
                                            style="background: transparent; border: none; cursor: pointer; color: #ef4444; font-size: 12px; font-weight: 800; padding: 2px 4px; border-radius: 3px; line-height: 1;" 
                                            title="Remove this artwork file">✕</button>
                                ` : ''}
                            </div>
                        </div>
                    </div>
                `;
            });

            artworkCardHtml += `
                    </div>
                </div>
            `;
        }

        if (artUrls.length > 0) {
            artworkCardHtml += `
                <div>
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 8px;">
                        Artwork Links (${artUrls.length})
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
            `;

            artUrls.forEach(url => {
                artworkCardHtml += `
                    <div class="cd-detail-subcard" style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 12px;">
                        <div style="display: flex; align-items: center; gap: 8px; min-width: 0; flex: 1;">
                            <svg width="14" height="14" fill="none" stroke="#10b981" viewBox="0 0 24 24" stroke-width="2.2" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                            <a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" 
                               style="font-size: 12px; font-weight: 600; color: #10b981; text-decoration: underline; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"
                               title="${escapeHtml(url)}">
                                ${escapeHtml(url)}
                            </a>
                        </div>
                        <div style="display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;">
                            <button type="button" 
                                    onclick="copyReferenceUrlToClipboard('${escapeHtml(url)}', this)" 
                                    style="background: transparent; border: 1px solid var(--card-border); color: var(--color-text-secondary); font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;"
                                    title="Copy link to clipboard">
                                Copy
                            </button>
                            <a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" 
                               style="background: #10b981; color: #ffffff; font-size: 10.5px; font-weight: 700; padding: 3px 8px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 2px;">
                                <span>Open ↗</span>
                            </a>
                        </div>
                    </div>
                `;
            });

            artworkCardHtml += `
                    </div>
                </div>
            `;
        }

        artworkCardHtml += `</div>`;
    }

    artworkCardHtml += `
            </div>
        </div>
    `;

    // 2. References & Assets Card Construction
    const refFiles = Array.isArray(task.reference_files_list) ? task.reference_files_list : [];
    const refUrls = Array.isArray(task.reference_urls_list) ? task.reference_urls_list : [];
    const totalRefs = refFiles.length + refUrls.length;

    let refCardHtml = `
        <div class="cd-detail-card">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border);">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(16, 185, 129, 0.12); color: #10b981; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                    </div>
                    <div style="display: flex; align-items: center; gap: 8px;">
                        <span style="font-size: 13.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-primary);">
                            References & Assets
                        </span>
                        ${totalRefs > 0 ? `
                            <span style="font-size: 10.5px; font-weight: 800; background: rgba(16, 185, 129, 0.12); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.25); padding: 1px 7px; border-radius: 9999px;">
                                ${totalRefs}
                            </span>
                        ` : ''}
                    </div>
                </div>
                <button type="button" 
                        onclick="toggleCampaignRefUploader(${task.id}, true)"
                        style="background: transparent; border: 1px solid var(--card-border); color: #10b981; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: all 0.15s;"
                        onmouseover="this.style.borderColor='#10b981';"
                        onmouseout="this.style.borderColor='var(--card-border)';">
                    <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                    <span>Attach Files / Links</span>
                </button>
            </div>

            <!-- Inline Uploader Dropzone / Form (Hidden by default) -->
            <div id="campaignRefUploader-${task.id}" style="display: none; padding: 14px; background: var(--subcard-bg); border: 1px solid var(--card-border); border-radius: 12px;">
                <form onsubmit="event.preventDefault(); uploadCampaignReferencesInline(${task.id});" style="display: flex; flex-direction: column; gap: 12px;">
                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 6px;">
                            Upload Files (Images, PDFs, Videos, Documents)
                        </label>
                        <input type="file" 
                               id="campaignRefFileInput-${task.id}" 
                               multiple 
                               style="width: 100%; box-sizing: border-box; font-size: 12px; color: var(--color-text-primary); background: var(--card-bg); border: 1px dashed var(--card-border); border-radius: 8px; padding: 10px 12px; cursor: pointer;">
                    </div>

                    <div>
                        <label style="display: block; font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.04em; margin-bottom: 6px;">
                            Or Add Reference Link (Figma, Drive, Loom, Miro)
                        </label>
                        <input type="url" 
                               id="campaignRefUrlInput-${task.id}" 
                               placeholder="https://www.figma.com/file/... or Google Drive link"
                               style="width: 100%; box-sizing: border-box; background: var(--card-bg); border: 1px solid var(--card-border); color: var(--color-text-primary); border-radius: 8px; padding: 8px 12px; font-size: 12.5px; outline: none;">
                    </div>

                    <div style="display: flex; align-items: center; justify-content: flex-end; gap: 8px; padding-top: 4px;">
                        <button type="button" 
                                onclick="toggleCampaignRefUploader(${task.id}, false)" 
                                class="cd-btn-outline" 
                                style="padding: 5px 12px; font-size: 11px;">
                            Cancel
                        </button>
                        <button type="submit" 
                                id="campaignRefSubmitBtn-${task.id}"
                                class="cd-btn-success" 
                                style="padding: 5px 14px; font-size: 11px;">
                            <span>Upload & Attach</span>
                        </button>
                    </div>
                </form>
            </div>

            <!-- References List / Actionable Empty State -->
            <div id="campaignRefView-${task.id}">
    `;

    if (totalRefs === 0) {
        refCardHtml += `
            <div id="campaignRefEmptyBox-${task.id}" style="padding: 22px 20px; background: var(--subcard-bg); border: 1.5px dashed var(--card-border); border-radius: 12px; text-align: center; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 10px;">
                <div style="width: 36px; height: 36px; border-radius: 50%; background: rgba(16, 185, 129, 0.08); color: #10b981; display: flex; align-items: center; justify-content: center;">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                </div>
                <div style="font-size: 12.5px; font-weight: 500; color: var(--color-text-secondary);">
                    No reference files or links attached to this deliverable.
                </div>
                <button type="button" 
                        onclick="toggleCampaignRefUploader(${task.id}, true)"
                        class="cd-btn-success"
                        style="padding: 6px 14px; font-size: 11.5px; border-radius: 7px; margin-top: 2px;">
                    <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4"/></svg>
                    <span>+ Attach Files or Links</span>
                </button>
            </div>
        `;
    } else {
        refCardHtml += `<div style="display: flex; flex-direction: column; gap: 16px;">`;

        if (refFiles.length > 0) {
            refCardHtml += `
                <div>
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 8px;">
                        Reference Files (${refFiles.length})
                    </div>
                    <div style="display: grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap: 12px;">
            `;

            refFiles.forEach(fileUrl => {
                const fname = getFilenameFromUrl(fileUrl);
                const ext = getFileExt(fname);
                const isImg = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'].includes(ext);
                const isPdf = ext === 'pdf';
                const isVid = ['mp4', 'webm', 'ogg', 'mov', 'avi'].includes(ext);

                refCardHtml += `
                    <div class="cd-detail-subcard" style="padding: 0; overflow: hidden; display: flex; flex-direction: column;">
                `;

                if (isImg) {
                    refCardHtml += `
                        <div style="height: 100px; width: 100%; background: #000; overflow: hidden; position: relative; cursor: pointer;"
                             onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(fileUrl)}')">
                            <img src="${escapeHtml(fileUrl)}" alt="${escapeHtml(fname)}" style="width: 100%; height: 100%; object-fit: cover;">
                            <div style="position: absolute; inset: 0; background: rgba(0,0,0,0.35); opacity: 0; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 11px; font-weight: 700; gap: 4px; transition: opacity 0.15s;"
                                 onmouseover="this.style.opacity='1'"
                                 onmouseout="this.style.opacity='0'">
                                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                <span>Preview</span>
                            </div>
                        </div>
                    `;
                } else {
                    refCardHtml += `
                        <div style="height: 70px; width: 100%; background: rgba(59, 130, 246, 0.08); display: flex; align-items: center; justify-content: center; gap: 8px; color: #2563eb; cursor: pointer;"
                             onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(fileUrl)}')">
                            <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                            <span style="font-size: 11px; font-weight: 800; letter-spacing: 0.05em;">${escapeHtml(ext.toUpperCase() || 'FILE')}</span>
                        </div>
                    `;
                }

                refCardHtml += `
                        <div style="padding: 10px; display: flex; flex-direction: column; gap: 6px; flex: 1;">
                            <div style="font-size: 11.5px; font-weight: 700; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(fname)}">
                                ${escapeHtml(fname)}
                            </div>
                            <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px; margin-top: auto; padding-top: 6px; border-top: 1px solid var(--card-border);">
                                <button type="button" 
                                        onclick="previewDeliverableArtwork('${escapeHtml(fileUrl)}', '${escapeHtml(fname)}', '${escapeHtml(fileUrl)}')" 
                                        style="background: transparent; border: 1px solid var(--card-border); color: #3b82f6; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 5px; cursor: pointer; display: inline-flex; align-items: center; gap: 3px;">
                                    <span>Preview</span>
                                </button>
                                <a href="${escapeHtml(fileUrl)}" download="${escapeHtml(fname)}" 
                                   style="background: rgba(16, 185, 129, 0.1); border: 1px solid rgba(16, 185, 129, 0.3); color: #10b981; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 3px;"
                                   title="Download file">
                                    <span>Download</span>
                                </a>
                            </div>
                        </div>
                    </div>
                `;
            });

            refCardHtml += `
                    </div>
                </div>
            `;
        }

        if (refUrls.length > 0) {
            refCardHtml += `
                <div>
                    <div style="font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 8px;">
                        Reference Links (${refUrls.length})
                    </div>
                    <div style="display: flex; flex-direction: column; gap: 8px;">
            `;

            refUrls.forEach(url => {
                refCardHtml += `
                    <div class="cd-detail-subcard" style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 8px 12px;">
                        <div style="display: flex; align-items: center; gap: 8px; min-width: 0; flex: 1;">
                            <svg width="14" height="14" fill="none" stroke="#2563eb" viewBox="0 0 24 24" stroke-width="2.2" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/></svg>
                            <a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" 
                               style="font-size: 12px; font-weight: 600; color: #2563eb; text-decoration: underline; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;"
                               title="${escapeHtml(url)}">
                                ${escapeHtml(url)}
                            </a>
                        </div>
                        <div style="display: inline-flex; align-items: center; gap: 6px; flex-shrink: 0;">
                            <button type="button" 
                                    onclick="copyReferenceUrlToClipboard('${escapeHtml(url)}', this)" 
                                    style="background: transparent; border: 1px solid var(--card-border); color: var(--color-text-secondary); font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;"
                                    title="Copy link to clipboard">
                                Copy
                            </button>
                            <a href="${escapeHtml(url)}" target="_blank" rel="noopener noreferrer" 
                               style="background: #2563eb; color: #ffffff; font-size: 10.5px; font-weight: 700; padding: 3px 8px; border-radius: 5px; text-decoration: none; display: inline-flex; align-items: center; gap: 2px;">
                                <span>Open ↗</span>
                            </a>
                        </div>
                    </div>
                `;
            });

            refCardHtml += `
                    </div>
                </div>
            `;
        }

        refCardHtml += `</div>`;
    }

    refCardHtml += `
            </div>
        </div>
    `;

    // 3. Consolidated Activity & History Card Construction
    const revs = Array.isArray(task.revisions_history) ? [...task.revisions_history] : [];
    if (revs.length === 0 && (Number(task.revisions) > 0 || task.revision_instructions)) {
        revs.push({
            round: Number(task.revisions) || 1,
            user_name: task.approver_name || 'Approver',
            instructions: task.revision_instructions || 'Revision requested',
            stage: 'Approval Stage',
            image_path: null,
            revision_deadline: task.revision_deadline || null,
            date: task.created_at_formatted || '',
            created_at: null,
            fixed_at: null,
            fixed_by_user_name: null
        });
    }
    const approvals = Array.isArray(task.approvals_history) ? [...task.approvals_history] : [];
    const reassignments = Array.isArray(task.reassignments_history) ? [...task.reassignments_history] : [];
    let activeHistoryTab = window.currentCampaignHistoryTab || 'approvals';
    if (!window.currentCampaignHistoryTab) {
        if (hasRevs && ['in progress', 'progress'].includes(stLower)) {
            activeHistoryTab = 'revisions';
        } else if (approvals.length === 0 && revs.length > 0) {
            activeHistoryTab = 'revisions';
        } else if (approvals.length === 0 && revs.length === 0 && reassignments.length > 0) {
            activeHistoryTab = 'reassignments';
        }
    }

    let historyCardHtml = `
        <div class="cd-detail-card" id="campaignHistoryCard">
            <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; padding-bottom: 12px; border-bottom: 1px solid var(--card-border); flex-wrap: wrap;">
                <div style="display: flex; align-items: center; gap: 10px;">
                    <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(245, 158, 11, 0.12); color: #d97706; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <span style="font-size: 13.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-primary);">
                        Activity & History
                    </span>
                </div>

                <!-- Tabs switcher -->
                <div style="display: inline-flex; align-items: center; background: var(--subcard-bg); padding: 3px; border-radius: 8px; border: 1px solid var(--card-border); gap: 2px;">
                    <button type="button" 
                            id="campaignHistoryTabBtn-approvals"
                            onclick="switchCampaignHistoryTab('approvals')" 
                            class="cd-history-tab-btn ${activeHistoryTab === 'approvals' ? 'active' : ''}">
                        <span>Approval Stages</span>
                        <span style="font-size: 10px; padding: 1px 6px; border-radius: 9999px; background: ${activeHistoryTab === 'approvals' ? 'rgba(59, 130, 246, 0.15)' : 'transparent'}; color: ${activeHistoryTab === 'approvals' ? '#2563eb' : 'inherit'}; font-weight: 800;">
                            ${approvals.length}
                        </span>
                    </button>
                    <button type="button" 
                            id="campaignHistoryTabBtn-revisions"
                            onclick="switchCampaignHistoryTab('revisions')" 
                            class="cd-history-tab-btn ${activeHistoryTab === 'revisions' ? 'active' : ''}">
                        <span>Revisions</span>
                        <span style="font-size: 10px; padding: 1px 6px; border-radius: 9999px; background: ${activeHistoryTab === 'revisions' ? 'rgba(239, 68, 68, 0.15)' : 'transparent'}; color: ${activeHistoryTab === 'revisions' ? '#ef4444' : 'inherit'}; font-weight: 800;">
                            ${revs.length}
                        </span>
                    </button>
                    <button type="button" 
                            id="campaignHistoryTabBtn-reassignments"
                            onclick="switchCampaignHistoryTab('reassignments')" 
                            class="cd-history-tab-btn ${activeHistoryTab === 'reassignments' ? 'active' : ''}">
                        <span>Reassignments</span>
                        <span style="font-size: 10px; padding: 1px 6px; border-radius: 9999px; background: ${activeHistoryTab === 'reassignments' ? 'rgba(59, 130, 246, 0.15)' : 'transparent'}; color: ${activeHistoryTab === 'reassignments' ? '#2563eb' : 'inherit'}; font-weight: 800;">
                            ${reassignments.length}
                        </span>
                    </button>
                </div>
            </div>

            <!-- Panel 1: Approvals History -->
            <div id="campaignHistoryPanel-approvals" style="display: ${activeHistoryTab === 'approvals' ? 'block' : 'none'};">
    `;

    if (approvals.length === 0) {
        historyCardHtml += `
            <div style="padding: 14px 16px; background: var(--subcard-bg); border: 1px solid var(--card-border); border-radius: 10px; display: flex; align-items: center; gap: 10px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" style="color: var(--color-text-secondary); flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <div style="font-size: 12px; color: var(--color-text-secondary);">
                    No approval submissions logged yet. Stage updates and reviews will appear here.
                </div>
            </div>
        `;
    } else {
        historyCardHtml += `<div style="display: flex; flex-direction: column; gap: 10px;">`;
        approvals.forEach((a) => {
            const dateStr = a.date || (a.created_at ? formatDateTimeDisplay(a.created_at) : '');
            const stageLower = (a.stage || '').toLowerCase();
            const isApproved = stageLower.includes('approved') || stageLower.includes('complete');

            const badgeColor = isApproved ? '#10b981' : '#2563eb';
            const badgeBg = isApproved ? 'rgba(16, 185, 129, 0.12)' : 'rgba(59, 130, 246, 0.12)';
            const badgeBorder = isApproved ? 'rgba(16, 185, 129, 0.3)' : 'rgba(59, 130, 246, 0.25)';

            historyCardHtml += `
                <div class="cd-detail-subcard" style="display: flex; flex-direction: column; gap: 8px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; background: ${badgeBg}; color: ${badgeColor}; border: 1px solid ${badgeBorder}; padding: 2px 8px; border-radius: 6px;">
                                ${escapeHtml(a.stage || 'Stage Update')}
                            </span>
                            <span style="font-size: 12px; font-weight: 700; color: var(--color-text-primary);">
                                ${escapeHtml(a.user_name || 'Team Member')}
                            </span>
                        </div>
                        ${dateStr ? `
                            <span style="font-size: 11px; color: var(--color-text-secondary); display: inline-flex; align-items: center; gap: 4px;">
                                <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                ${escapeHtml(dateStr)}
                            </span>
                        ` : ''}
                    </div>
                    ${a.notes ? `
                        <div style="font-size: 12px; color: var(--color-text-secondary); line-height: 1.45; padding-left: 2px;">
                            ${escapeHtml(a.notes)}
                        </div>
                    ` : ''}
                </div>
            `;
        });
        historyCardHtml += `</div>`;
    }

    historyCardHtml += `
            </div>

            <!-- Panel 2: Revisions History -->
            <div id="campaignHistoryPanel-revisions" style="display: ${activeHistoryTab === 'revisions' ? 'block' : 'none'};">
    `;

    if (revs.length === 0) {
        historyCardHtml += `
            <div style="padding: 14px 16px; background: var(--subcard-bg); border: 1px solid var(--card-border); border-radius: 10px; display: flex; align-items: center; gap: 10px;">
                <svg width="16" height="16" fill="none" stroke="#10b981" viewBox="0 0 24 24" stroke-width="2" style="flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <div style="font-size: 12px; color: var(--color-text-secondary);">
                    <strong style="color: var(--color-text-primary);">No revisions requested.</strong> This deliverable has completed its cycles without revisions.
                </div>
            </div>
        `;
    } else {
        historyCardHtml += `<div style="display: flex; flex-direction: column; gap: 12px;">`;
        revs.forEach((r, idx) => {
            const roundNum = r.round !== undefined ? r.round : (revs.length - idx);
            const dateStr = r.date || (r.created_at ? formatDateTimeDisplay(r.created_at) : '');
            const hasImage = Boolean(r.image_path);
            
            let isResolved = Boolean(r.fixed_at);
            let submittedDateStr = r.fixed_at ? (typeof formatDateTimeDisplay === 'function' ? formatDateTimeDisplay(r.fixed_at) : r.fixed_at) : '';
            let fixedByName = r.fixed_by_user_name || (r.fixed_by_user ? r.fixed_by_user.name : (r.fixedByUser ? r.fixedByUser.name : ''));

            // Fallback for historical records where fixed_at wasn't saved yet:
            if (!isResolved) {
                const isPastRound = (idx > 0);
                const isDeliverableInApprovalOrDone = ['approval stage', 'approval', 'review', 'done', 'completed', 'complete'].includes(stLower);
                let matchingApproval = null;
                if (Array.isArray(approvals) && approvals.length > 0) {
                    const rTime = r.created_at ? new Date(r.created_at).getTime() : 0;
                    matchingApproval = approvals.find(app => {
                        const appTime = app.created_at ? new Date(app.created_at).getTime() : 0;
                        return appTime >= (rTime - 1000);
                    });
                }
                if (isPastRound || isDeliverableInApprovalOrDone || matchingApproval) {
                    isResolved = true;
                    if (matchingApproval) {
                        submittedDateStr = matchingApproval.date || (matchingApproval.created_at ? formatDateTimeDisplay(matchingApproval.created_at) : '');
                        if (!fixedByName) fixedByName = matchingApproval.user_name;
                    } else if (task.updated_at) {
                        submittedDateStr = formatDateTimeDisplay(task.updated_at);
                    }
                }
            }

            historyCardHtml += `
                <div class="cd-detail-subcard" style="display: flex; flex-direction: column; gap: 10px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            <span style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; background: rgba(245, 158, 11, 0.15); color: #d97706; border: 1px solid rgba(245, 158, 11, 0.35); padding: 2px 8px; border-radius: 6px;">
                                Round ${roundNum}
                            </span>
                            <span style="font-size: 12px; font-weight: 700; color: var(--color-text-primary);">
                                By ${escapeHtml(r.user_name || 'Approver')}
                            </span>
                            <span style="font-size: 11px; color: var(--color-text-secondary);">
                                • from ${escapeHtml(r.stage || 'Approval Stage')}
                            </span>
                            ${dateStr ? `
                                <span style="font-size: 11px; color: var(--color-text-secondary); display: inline-flex; align-items: center; gap: 4px;" title="Revision requested on ${escapeHtml(dateStr)}">
                                    <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    Requested: ${escapeHtml(dateStr)}
                                </span>
                            ` : ''}
                        </div>
                        <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                            ${isResolved ? `
                                <span style="font-size: 10.5px; font-weight: 700; background: rgba(16, 185, 129, 0.14); color: #10b981; border: 1px solid rgba(16, 185, 129, 0.35); padding: 2px 8px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px;">
                                    <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                    Submitted to Approval
                                </span>
                                ${submittedDateStr ? `
                                    <span style="font-size: 11px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 4px;" title="Revision completed & submitted to approval on ${escapeHtml(submittedDateStr)}${fixedByName ? ' by ' + escapeHtml(fixedByName) : ''}">
                                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                        Submitted: ${escapeHtml(submittedDateStr)}${fixedByName ? ` (${escapeHtml(fixedByName)})` : ''}
                                    </span>
                                ` : ''}
                            ` : `
                                <span style="font-size: 10.5px; font-weight: 700; background: rgba(245, 158, 11, 0.14); color: #d97706; border: 1px solid rgba(245, 158, 11, 0.35); padding: 2px 8px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px;">
                                    <svg width="11" height="11" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                    Awaiting Updates
                                </span>
                            `}
                        </div>
                    </div>

                    ${r.instructions ? `
                        <div style="padding: 10px 12px; background: var(--card-bg); border: 1px solid var(--card-border); border-radius: 8px; font-size: 12.5px; line-height: 1.55; color: var(--color-text-primary); white-space: pre-wrap; word-break: break-word;">
                            ${escapeHtml(r.instructions)}
                        </div>
                    ` : ''}

                    ${r.revision_deadline ? `
                        <div style="font-size: 11px; color: #ef4444; font-weight: 600; display: inline-flex; align-items: center; gap: 4px;">
                            <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            Revision Deadline: ${escapeHtml(r.revision_deadline)}
                        </div>
                    ` : ''}

                    ${hasImage ? `
                        <div style="display: flex; align-items: center; gap: 10px; margin-top: 2px;">
                            <button type="button" 
                                    onclick="previewDeliverableArtwork('${escapeHtml(r.image_path)}', 'Revision Markup - Round ${roundNum}', '${escapeHtml(r.image_path)}')" 
                                    style="background: var(--card-bg); border: 1px solid var(--card-border); color: #3b82f6; font-size: 11px; font-weight: 700; padding: 5px 12px; border-radius: 6px; cursor: pointer; display: inline-flex; align-items: center; gap: 5px;">
                                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                                <span>View Annotated Markup</span>
                            </button>
                        </div>
                    ` : ''}
                </div>
            `;
        });
        historyCardHtml += `</div>`;
    }

    historyCardHtml += `
            </div>

            <!-- Panel 3: Reassignments History -->
            <div id="campaignHistoryPanel-reassignments" style="display: ${activeHistoryTab === 'reassignments' ? 'block' : 'none'};">
    `;

    if (reassignments.length === 0) {
        historyCardHtml += `
            <div style="padding: 14px 16px; background: var(--subcard-bg); border: 1px solid var(--card-border); border-radius: 10px; display: flex; align-items: center; gap: 10px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2" style="color: var(--color-text-secondary); flex-shrink: 0;"><path stroke-linecap="round" stroke-linejoin="round" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                <div style="font-size: 12px; color: var(--color-text-secondary);">
                    No reassignments recorded. The original assigned team member is responsible for this deliverable.
                </div>
            </div>
        `;
    } else {
        historyCardHtml += `<div style="display: flex; flex-direction: column; gap: 10px;">`;
        reassignments.forEach((re) => {
            const dateStr = re.date || (re.created_at ? formatDateTimeDisplay(re.created_at) : '');
            historyCardHtml += `
                <div class="cd-detail-subcard" style="display: flex; flex-direction: column; gap: 8px;">
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <span style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; background: rgba(59, 130, 246, 0.12); color: #2563eb; border: 1px solid rgba(59, 130, 246, 0.25); padding: 2px 8px; border-radius: 6px;">
                                ${escapeHtml(re.from_user_name || 'Unassigned')} → ${escapeHtml(re.to_user_name || 'Unknown')}
                            </span>
                            <span style="font-size: 12px; font-weight: 600; color: var(--color-text-secondary);">
                                Reassigned by <strong style="color: var(--color-text-primary);">${escapeHtml(re.reassigned_by_name || 'Manager')}</strong>
                            </span>
                        </div>
                        ${dateStr ? `
                            <span style="font-size: 11px; color: var(--color-text-secondary); display: inline-flex; align-items: center; gap: 4px;">
                                <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                                ${escapeHtml(dateStr)}
                            </span>
                        ` : ''}
                    </div>
                    ${re.reason ? `
                        <div style="padding: 8px 12px; background: rgba(59, 130, 246, 0.05); border-left: 3px solid #3b82f6; border-radius: 6px; font-size: 12px; line-height: 1.45; color: var(--color-text-primary);">
                            <strong style="color: #2563eb; font-size: 11px; text-transform: uppercase; letter-spacing: 0.04em;">Reason:</strong> ${escapeHtml(re.reason)}
                        </div>
                    ` : ''}
                </div>
            `;
        });
        historyCardHtml += `</div>`;
    }

    historyCardHtml += `
            </div>
        </div>
    `;

    // 4. Workflow Stages Card Construction (Sidebar)
    const stagesDef = [
        {
            key: 'todo',
            name: 'To Do',
            desc: 'Task Backlog & Briefing',
            color: '#64748b',
            accent: '#94a3b8',
            bg: 'rgba(148, 163, 184, 0.1)',
            border: 'rgba(148, 163, 184, 0.25)',
        },
        {
            key: 'inprogress',
            name: 'In Progress',
            desc: 'Production & Creative Work',
            color: '#2563eb',
            accent: '#3b82f6',
            bg: 'rgba(59, 130, 246, 0.1)',
            border: 'rgba(59, 130, 246, 0.25)',
        },
        {
            key: 'approval',
            name: 'Approval Stage',
            desc: 'Internal Review & Sign-off',
            color: '#d97706',
            accent: '#f59e0b',
            bg: 'rgba(245, 158, 11, 0.1)',
            border: 'rgba(245, 158, 11, 0.25)',
        },
        {
            key: 'complete',
            name: 'Complete',
            desc: 'Approved & Finalized',
            color: '#059669',
            accent: '#10b981',
            bg: 'rgba(16, 185, 129, 0.1)',
            border: 'rgba(16, 185, 129, 0.25)',
        }
    ];

    let currentStageIndex = 0;
    if (['in progress', 'progress', 'on hold'].includes(stLower)) {
        currentStageIndex = 1;
    } else if (['approval stage', 'approval', 'review', 'under review'].includes(stLower)) {
        currentStageIndex = 2;
    } else if (['done', 'completed', 'complete'].includes(stLower)) {
        currentStageIndex = 3;
    } else {
        currentStageIndex = 0;
    }

    const currentStageObj = stagesDef[currentStageIndex];

    let stageStepsHtml = '';
    stagesDef.forEach((stg, idx) => {
        const isPast = idx < currentStageIndex;
        const isCurrent = idx === currentStageIndex;
        const isFuture = idx > currentStageIndex;

        let stageContext = stg.desc;
        if (isCurrent) {
            if (stg.key === 'todo') {
                stageContext = task.assignee_name && task.assignee_name !== 'Unassigned' 
                    ? `Assigned to ${escapeHtml(task.assignee_name)}` 
                    : 'Awaiting task start';
            } else if (stg.key === 'inprogress') {
                const revCount = Number(task.revisions) || 0;
                stageContext = revCount > 0 
                    ? `Under revision • Round ${revCount}` 
                    : (task.assignee_name && task.assignee_name !== 'Unassigned' ? `Working: ${escapeHtml(task.assignee_name)}` : 'In active production');
            } else if (stg.key === 'approval') {
                stageContext = task.approver_name 
                    ? `Reviewing: ${escapeHtml(task.approver_name)}` 
                    : 'Submitted for approval';
            } else if (stg.key === 'complete') {
                stageContext = 'Deliverable approved & completed';
            }
        }

        let dotHtml = '';
        if (isPast) {
            dotHtml = `
                <div style="width: 24px; height: 24px; border-radius: 50%; background: #10b981; color: #ffffff; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-shadow: 0 1px 3px rgba(16,185,129,0.3);">
                    <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                </div>
            `;
        } else if (isCurrent) {
            dotHtml = `
                <div style="width: 24px; height: 24px; border-radius: 50%; background: ${stg.accent}; color: #ffffff; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 11px; font-weight: 900; box-shadow: 0 0 0 3.5px ${stg.bg}, 0 2px 6px ${stg.bg};">
                    ${idx + 1}
                </div>
            `;
        } else {
            dotHtml = `
                <div style="width: 24px; height: 24px; border-radius: 50%; background: var(--subcard-bg); border: 1.5px solid var(--card-border); color: var(--color-text-secondary); display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 11px; font-weight: 700; opacity: 0.7;">
                    ${idx + 1}
                </div>
            `;
        }

        const isLast = idx === stagesDef.length - 1;
        const lineStyle = isPast 
            ? 'background: #10b981;' 
            : (isCurrent ? `background: linear-gradient(to bottom, ${stg.accent}, var(--card-border));` : 'background: var(--card-border);');

        stageStepsHtml += `
            <div style="display: flex; gap: 12px; position: relative;">
                <!-- Left: Dot + Connector line -->
                <div style="display: flex; flex-direction: column; align-items: center; width: 24px; flex-shrink: 0;">
                    ${dotHtml}
                    ${!isLast ? `<div style="width: 2px; flex: 1; min-height: 24px; margin: 4px 0; ${lineStyle} transition: background 0.2s;"></div>` : ''}
                </div>

                <!-- Right: Stage info & badge -->
                <div style="flex: 1; min-width: 0; padding-bottom: ${isLast ? '0' : '14px'};">
                    <div style="${isCurrent ? `background: ${stg.bg}; border: 1px solid ${stg.border}; padding: 7px 10px; border-radius: 8px;` : 'padding: 2px 0;'} transition: all 0.15s;">
                        <div style="display: flex; align-items: center; justify-content: space-between; gap: 6px;">
                            <span style="font-size: 12px; font-weight: ${isCurrent ? '800' : (isPast ? '700' : '600')}; color: ${isCurrent ? 'var(--color-text-primary)' : (isPast ? 'var(--color-text-primary)' : 'var(--color-text-secondary)')}; display: inline-flex; align-items: center; gap: 5px;">
                                <span>${stg.name}</span>
                            </span>
                            ${isCurrent ? `
                                <span style="font-size: 9px; font-weight: 900; letter-spacing: 0.05em; text-transform: uppercase; color: ${stg.accent}; background: ${stg.bg}; border: 1px solid ${stg.border}; padding: 2px 6px; border-radius: 4px; flex-shrink: 0;">
                                    ACTIVE
                                </span>
                            ` : (isPast ? `
                                <span style="font-size: 9px; font-weight: 700; color: #10b981; display: inline-flex; align-items: center; gap: 2px; flex-shrink: 0;">
                                    <svg width="10" height="10" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                                    <span>Done</span>
                                </span>
                            ` : '')}
                        </div>
                        <div style="font-size: 11px; color: ${isCurrent ? stg.accent : 'var(--color-text-secondary)'}; font-weight: ${isCurrent ? '600' : '500'}; margin-top: 2px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(stageContext)}">
                            ${escapeHtml(stageContext)}
                        </div>
                    </div>
                </div>
            </div>
        `;
    });

    let stagesCardHtml = `
        <div class="cd-detail-card">
            <div style="display: flex; align-items: center; justify-content: space-between; padding-bottom: 10px; border-bottom: 1px solid var(--card-border);">
                <div style="display: flex; align-items: center; gap: 8px;">
                    <div style="width: 24px; height: 24px; border-radius: 6px; background: rgba(59, 130, 246, 0.12); color: #3b82f6; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                    </div>
                    <span style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-secondary);">
                        Stages & Progress
                    </span>
                </div>
                <span style="font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: ${currentStageObj.accent}; background: ${currentStageObj.bg}; border: 1px solid ${currentStageObj.border}; padding: 2px 7px; border-radius: 9999px;">
                    Stage ${currentStageIndex + 1} of 4 • ${currentStageObj.name}
                </span>
            </div>

            <div style="display: flex; flex-direction: column; padding: 4px 2px 0 2px;">
                ${stageStepsHtml}
            </div>
        </div>
    `;

    // 5. Quick Actions Card Construction (Sidebar)
    const isToDo = ['to do', 'todo'].includes(stLower);
    const isInProgress = ['in progress', 'progress'].includes(stLower);
    const isApproval = ['approval stage', 'approval', 'review', 'under review'].includes(stLower);
    const isDone = ['done', 'completed', 'complete'].includes(stLower);

    const currentUserId = Number(kanbanCurrentUserId);
    const userRole = (kanbanCurrentUserRole || '').toLowerCase().trim();
    const isAdmin = Boolean(kanbanIsAdmin || ['admin', 'owner', 'operations manager'].includes(userRole));
    const isBrandManager = Boolean(userRole === 'brand manager' || (kanbanProjectBrandManagerId && Number(kanbanProjectBrandManagerId) === currentUserId));

    const isOutlineCard = ['outlines', 'outline'].includes((task.post_type || '').toLowerCase().trim());
    const isAssigningDesigner = isOutlineCard && (!task.designer_id || task.approval_stage === 'Coordinator');
    const isCoordinatorOfTask = Boolean(isOutlineCard && currentUserId && (
        (task.coordinator_id && Number(task.coordinator_id) === currentUserId) ||
        (kanbanProjectCoordinatorId && Number(kanbanProjectCoordinatorId) === currentUserId) ||
        userRole === 'coordinator'
    ));

    // Assigned users: assignee (writer/designer), coordinator (for outline), or designated approver
    const isAssignee = Boolean(currentUserId && (
        (task.writer_id && Number(task.writer_id) === currentUserId) || 
        (task.designer_id && Number(task.designer_id) === currentUserId)
    ));
    const isDesignatedApprover = Boolean(currentUserId && (
        (task.approver_id && Number(task.approver_id) === currentUserId) ||
        (kanbanProjectExplicitApproverId && Number(kanbanProjectExplicitApproverId) === currentUserId) ||
        ['approver', 'approver coordinator'].includes(userRole)
    ));
    const isAssignedUser = Boolean(isAssignee || isDesignatedApprover || isCoordinatorOfTask);

    // Permission check for Quick Actions: only assigned users, brand manager, and admin
    const canAccessQuickActions = Boolean(isAdmin || isBrandManager || isAssignedUser);

    let quickActionsHtml = '';
    if (canAccessQuickActions) {
        if (isToDo && (isAssignee || isBrandManager || isAdmin || isCoordinatorOfTask)) {
            if (isAssigningDesigner) {
                quickActionsHtml += `
                    <button type="button" class="cd-btn-primary" style="width: 100%; background: #f59e0b; border-color: #f59e0b;" onclick="openCampaignReassignModal(${task.id})">
                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
                        <span>Assign Designer</span>
                    </button>
                `;
            } else {
                quickActionsHtml += `
                    <button type="button" class="cd-btn-primary" style="width: 100%;" onclick="transitionDeliverableStatus(${task.id}, 'In Progress')">
                        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M14.752 11.168l-3.197-2.132A1 1 0 0010 9.87v4.263a1 1 0 001.555.832l3.197-2.132a1 1 0 000-1.664z"/><path stroke-linecap="round" stroke-linejoin="round" d="M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                        <span>Start Task</span>
                    </button>
                `;
            }
        } else if (isInProgress && (isAssignee || isBrandManager || isAdmin)) {
            quickActionsHtml += `
                <button type="button" class="cd-btn-primary" style="width: 100%;" onclick="transitionDeliverableStatus(${task.id}, 'Approval Stage')">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    <span>Submit for Approval</span>
                </button>
            `;
        } else if (isApproval && (isDesignatedApprover || isBrandManager || isAdmin)) {
            quickActionsHtml += `
                <button type="button" class="cd-btn-success" style="width: 100%;" onclick="transitionDeliverableStatus(${task.id}, 'Done')">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <span>Approve & Mark Complete</span>
                </button>
                <button type="button" class="cd-btn-outline" style="width: 100%; color: #8b5cf6; border-color: rgba(139,92,246,0.35); background: rgba(139,92,246,0.08); display: flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; font-size: 12px; font-weight: 700; border-radius: 8px; cursor: pointer; transition: all 0.15s;" onmouseover="this.style.background='rgba(139,92,246,0.16)'" onmouseout="this.style.background='rgba(139,92,246,0.08)'" onclick="openCampaignFurtherApproverModal(${task.id})">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/></svg>
                    <span>Send to Further Approver</span>
                </button>
                <button type="button" class="cd-btn-danger" style="width: 100%;" onclick="openRevisionPromptModal(${task.id}, 'In Progress', '${escapeHtml(task.status || 'Approval Stage')}', document.getElementById('kanban-card-${task.id}'))">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    <span>Request Revisions</span>
                </button>
                <button type="button" class="cd-btn-outline" style="width: 100%;" onclick="transitionDeliverableStatus(${task.id}, 'In Progress')">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                    <span>Return to In Progress</span>
                </button>
            `;
        } else if (isDone && (isDesignatedApprover || isBrandManager || isAdmin)) {
            quickActionsHtml += `
                <button type="button" class="cd-btn-outline" style="width: 100%;" onclick="transitionDeliverableStatus(${task.id}, 'In Progress')">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    <span>Reopen Task (In Progress)</span>
                </button>
                <button type="button" class="cd-btn-danger" style="width: 100%;" onclick="openRevisionPromptModal(${task.id}, 'In Progress', '${escapeHtml(task.status || 'Done')}', document.getElementById('kanban-card-${task.id}'))">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    <span>Request Revisions</span>
                </button>
            `;
        }

        if (canUserReassignDeliverable(task)) {
            const isOutlineCard = ['outlines', 'outline'].includes((task.post_type || '').toLowerCase().trim());
            const isAssigningDesigner = isOutlineCard && (!task.designer_id || task.approval_stage === 'Coordinator');
            if (!isToDo || !isAssigningDesigner) {
                quickActionsHtml += `
                    <button type="button" class="cd-btn-outline" style="width: 100%; color: #3b82f6; border-color: rgba(59,130,246,0.3); background: rgba(59,130,246,0.06); display: flex; align-items: center; justify-content: center; gap: 6px; padding: 9px 14px; font-size: 12px; font-weight: 700; border-radius: 8px; cursor: pointer; transition: all 0.15s;" onmouseover="this.style.background='rgba(59,130,246,0.12)'" onmouseout="this.style.background='rgba(59,130,246,0.06)'" onclick="openCampaignReassignModal(${task.id})">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
                        <span>${isAssigningDesigner ? 'Assign Designer' : 'Reassign Deliverable'}</span>
                    </button>
                `;
            }
        }

        const taskAssignedId = task.writer_id || task.designer_id || task.coordinator_id || null;
        const taskHasAssignee = Boolean(taskAssignedId);
        const canEditCard = taskHasAssignee
            ? Boolean(isAdmin || isAssignee)
            : Boolean(isAdmin || isBrandManager || (task.created_by && Number(task.created_by) === currentUserId));
        if (canEditCard) {
            quickActionsHtml += `
                <button type="button" class="cd-btn-outline" style="width: 100%;" onclick="closeCampaignDetailsModal(); setTimeout(() => { toggleCardEditor(${task.id}, true); const el = document.getElementById('kanban-card-${task.id}'); if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' }); }, 150);">
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                    <span>Edit in Kanban Card</span>
                </button>
            `;
        }
    }

    let actionsCardHtml = (canAccessQuickActions && quickActionsHtml.trim()) ? `
        <div class="cd-detail-card">
            <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-secondary); padding-bottom: 10px; border-bottom: 1px solid var(--card-border);">
                Quick Actions
            </div>
            <div style="display: flex; flex-direction: column; gap: 8px;">
                ${quickActionsHtml}
            </div>
        </div>
    ` : '';

    // 6. Task Details Card Construction (Sidebar)
    let detailsCardHtml = `
        <div class="cd-detail-card">
            <div style="font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: var(--color-text-secondary); padding-bottom: 10px; border-bottom: 1px solid var(--card-border);">
                Task Details
            </div>
            <div style="display: flex; flex-direction: column; gap: 12px; font-size: 12.5px;">
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Project</span>
                    <span style="font-weight: 700; color: var(--color-text-primary); text-align: right; max-width: 170px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${escapeHtml(kanbanProjectName)}">
                        ${escapeHtml(kanbanProjectName)}
                    </span>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Status</span>
                    <span style="font-size: 10.5px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: ${taskStatusColor}; background: ${taskStatusBg}; border: 1px solid ${taskStatusBorder}; padding: 2px 8px; border-radius: 6px;">
                        ${escapeHtml(task.status || 'To Do')}
                    </span>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Priority</span>
                    <span style="font-weight: 700; color: ${prioColor}; display: inline-flex; align-items: center; gap: 5px;">
                        <span style="width: 6px; height: 6px; border-radius: 50%; background: ${prioColor};"></span>
                        <span>${escapeHtml(prio)}</span>
                    </span>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Deliverable Type</span>
                    <span style="font-weight: 700; color: var(--badge-blue-text, #93c5fd); background: var(--badge-blue-bg, rgba(59, 130, 246, 0.18)); border: 1px solid var(--badge-blue-border, rgba(147, 197, 253, 0.35)); padding: 1px 7px; border-radius: 5px; font-size: 11px;">
                        ${escapeHtml(task.post_type || 'Outlines')}
                    </span>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding-top: 6px; border-top: 1px dashed var(--card-border);">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Coordinator</span>
                    <span style="font-weight: 700; color: #a855f7; display: inline-flex; align-items: center; gap: 6px;">
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/></svg>
                        <span>${escapeHtml(task.coordinator_name || 'Coordinator')}</span>
                    </span>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Assignee</span>
                    <div style="display: flex; align-items: center; gap: 6px;">
                        <span style="font-weight: 700; color: var(--color-text-primary); display: inline-flex; align-items: center; gap: 6px;">
                            <span style="width: 20px; height: 20px; border-radius: 50%; background: var(--badge-blue-bg, rgba(59, 130, 246, 0.18)); color: var(--badge-blue-text, #93c5fd); display: inline-flex; align-items: center; justify-content: center; font-size: 9px; font-weight: 900;">
                                ${escapeHtml((task.assignee_name || 'U').charAt(0).toUpperCase())}
                            </span>
                            <span>${escapeHtml(task.assignee_name || 'Unassigned')}</span>
                        </span>
                        ${canUserReassignDeliverable(task) ? `
                        <button type="button" 
                                onclick="openCampaignReassignModal(${task.id})" 
                                style="background: var(--badge-blue-bg, rgba(59,130,246,0.15)); border: 1px solid var(--badge-blue-border, rgba(147,197,253,0.35)); color: var(--badge-blue-text, #93c5fd); padding: 2px 8px; border-radius: 6px; font-size: 10.5px; font-weight: 700; cursor: pointer; transition: all 0.15s;" 
                                onmouseover="this.style.background='rgba(59,130,246,0.25)'" 
                                onmouseout="this.style.background='var(--badge-blue-bg, rgba(59,130,246,0.15))'" 
                                title="${(['outlines', 'outline'].includes((task.post_type || '').toLowerCase().trim()) && (!task.designer_id || task.approval_stage === 'Coordinator')) ? 'Assign designer' : 'Reassign deliverable assignee'}">
                            ${(['outlines', 'outline'].includes((task.post_type || '').toLowerCase().trim()) && (!task.designer_id || task.approval_stage === 'Coordinator')) ? 'Assign Designer' : 'Reassign'}
                        </button>
                        ` : ''}
                    </div>
                </div>

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Approver</span>
                    <span style="font-weight: 700; color: ${task.approver_name ? 'var(--color-text-primary)' : 'var(--color-text-secondary)'}; display: inline-flex; align-items: center; gap: 6px;">
                        ${task.approver_name ? `
                            <span style="width: 20px; height: 20px; border-radius: 50%; background: rgba(16, 185, 129, 0.15); color: #10b981; display: inline-flex; align-items: center; justify-content: center; font-size: 9px; font-weight: 900;">
                                ${escapeHtml(task.approver_name.charAt(0).toUpperCase())}
                            </span>
                            <span>${escapeHtml(task.approver_name)}</span>
                        ` : `<span>Unassigned</span>`}
                    </span>
                </div>

                ${(task.further_approver_name || task.further_approver_id) ? `
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Further Approver</span>
                    <span style="font-weight: 700; color: var(--color-text-primary); display: inline-flex; align-items: center; gap: 6px;">
                        <span style="width: 20px; height: 20px; border-radius: 50%; background: rgba(139, 92, 246, 0.15); color: #8b5cf6; display: inline-flex; align-items: center; justify-content: center; font-size: 9px; font-weight: 900;">
                            ${escapeHtml((task.further_approver_name || 'F').charAt(0).toUpperCase())}
                        </span>
                        <span>${escapeHtml(task.further_approver_name || 'Further Approver')}</span>
                    </span>
                </div>
                ` : ''}

                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px; padding-top: 6px; border-top: 1px dashed var(--card-border);">
                    <span style="color: var(--color-text-secondary); font-weight: 500;">Due Date</span>
                    <span style="font-weight: 700; color: var(--color-text-primary); display: inline-flex; align-items: center; gap: 5px;">
                        <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span>${escapeHtml(task.deadline_formatted || 'No deadline')}</span>
                    </span>
                </div>

                ${task.designer_deadline ? `
                <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                    <span style="color: #ec4899; font-weight: 500;">Designer Deadline</span>
                    <span style="font-weight: 700; color: #ec4899; display: inline-flex; align-items: center; gap: 5px;">
                        <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span>${escapeHtml(task.designer_deadline_formatted || formatLocalDateStr(task.designer_deadline))}</span>
                    </span>
                </div>
                ` : ''}

                ${task.created_at_formatted ? `
                    <div style="display: flex; align-items: center; justify-content: space-between; gap: 8px;">
                        <span style="color: var(--color-text-secondary); font-weight: 500;">Created</span>
                        <span style="font-weight: 600; color: var(--color-text-secondary);">
                            ${escapeHtml(task.created_at_formatted)}
                        </span>
                    </div>
                ` : ''}
            </div>
        </div>
    `;

    // Assembly into Two-Column Split Layout
    body.innerHTML = `
        <div class="campaign-detail-layout" style="display: grid; grid-template-columns: minmax(0, 1.8fr) minmax(320px, 1fr); gap: 24px; align-items: start;">
            <!-- Left Column: Content Canvas (~70%) -->
            <div style="display: flex; flex-direction: column; gap: 20px; min-width: 0;">
                ${revisionBannerHtml}
                ${briefCardHtml}
                ${artworkCardHtml}
                ${refCardHtml}
                ${historyCardHtml}
            </div>

            <!-- Right Column: Metadata & Quick Actions Sidebar (~30%) -->
            <div style="display: flex; flex-direction: column; gap: 20px; position: sticky; top: 12px;">
                ${stagesCardHtml}
                ${actionsCardHtml}
                ${detailsCardHtml}
            </div>
        </div>
    `;
}

// Inline Brief Editor Handlers
function toggleCampaignBriefEditor(taskId, show) {
    const view = document.getElementById('campaignBriefView-' + taskId);
    const editor = document.getElementById('campaignBriefEditor-' + taskId);
    if (view && editor) {
        view.style.display = show ? 'none' : 'block';
        editor.style.display = show ? 'block' : 'none';
        if (show) {
            const input = document.getElementById('campaignBriefInputConcept-' + taskId);
            if (input) input.focus();
        }
    }
}

async function saveCampaignBriefInline(taskId) {
    const conceptInput = document.getElementById('campaignBriefInputConcept-' + taskId);
    const notesInput = document.getElementById('campaignBriefInputNotes-' + taskId);
    const saveBtn = document.getElementById('campaignBriefSaveBtn-' + taskId);

    const concept = conceptInput ? conceptInput.value.trim() : '';
    const notes = notesInput ? notesInput.value.trim() : '';

    if (saveBtn) {
        saveBtn.disabled = true;
        saveBtn.innerHTML = `
            <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation: spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke-width="3" stroke-dasharray="32" stroke-linecap="round"/></svg>
            <span>Saving…</span>
        `;
    }

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

    try {
        const res = await fetch(`/deliverables/${taskId}/quick-update-kanban`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken || '',
                'Accept': 'application/json'
            },
            body: JSON.stringify({ concept, notes })
        });

        const data = await res.json();
        if (!res.ok || !data.success) {
            alert(data.message || 'Failed to save deliverable brief.');
            if (saveBtn) {
                saveBtn.disabled = false;
                saveBtn.innerHTML = '<span>Save Brief</span>';
            }
            return;
        }

        if (campaignDeliverablesData[taskId]) {
            campaignDeliverablesData[taskId].concept = concept;
            campaignDeliverablesData[taskId].notes = notes;
            renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
        }

        window.dispatchEvent(new CustomEvent('toast', { detail: { message: 'Deliverable brief updated successfully', type: 'success' } }));
    } catch (err) {
        console.error('Error saving brief inline:', err);
        alert('Network error while saving brief.');
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.innerHTML = '<span>Save Brief</span>';
        }
    }
}

// Inline References Handlers
function toggleCampaignRefUploader(taskId, show) {
    const uploader = document.getElementById('campaignRefUploader-' + taskId);
    const emptyBox = document.getElementById('campaignRefEmptyBox-' + taskId);
    if (uploader) {
        uploader.style.display = show ? 'block' : 'none';
        if (emptyBox) {
            emptyBox.style.display = show ? 'none' : 'flex';
        }
        if (show) {
            const fileInput = document.getElementById('campaignRefFileInput-' + taskId);
            if (fileInput) fileInput.focus();
        }
    }
}

async function uploadCampaignReferencesInline(taskId) {
    const fileInput = document.getElementById('campaignRefFileInput-' + taskId);
    const urlInput = document.getElementById('campaignRefUrlInput-' + taskId);
    const submitBtn = document.getElementById('campaignRefSubmitBtn-' + taskId);

    const hasFiles = fileInput && fileInput.files && fileInput.files.length > 0;
    const urlVal = urlInput ? urlInput.value.trim() : '';

    if (!hasFiles && !urlVal) {
        alert('Please choose a file or enter a reference URL to attach.');
        return;
    }

    if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.innerHTML = `
            <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="animation: spin 1s linear infinite;"><circle cx="12" cy="12" r="10" stroke-width="3" stroke-dasharray="32" stroke-linecap="round"/></svg>
            <span>Uploading…</span>
        `;
    }

    const fd = new FormData();
    fd.append('action', 'save_only');
    if (hasFiles) {
        Array.from(fileInput.files).forEach(f => fd.append('reference_files[]', f));
    }
    if (urlVal) {
        fd.append('reference_urls[]', urlVal);
    }

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;

    if (hasFiles && window.showHighlightedUpload) {
        window.showHighlightedUpload({
            title: 'Uploading Reference Files…',
            filename: Array.from(fileInput.files).map(f => f.name).join(', '),
            type: 'reference',
            percent: 15,
            status: 'Uploading references to server…'
        });
    }

    try {
        const data = await new Promise((resolve, reject) => {
            const xhr = new XMLHttpRequest();
            xhr.open('POST', `/deliverables/${taskId}/submit`);
            xhr.setRequestHeader('X-CSRF-TOKEN', csrfToken || '');
            xhr.setRequestHeader('Accept', 'application/json');

            if (hasFiles) {
                xhr.upload.onprogress = function(e) {
                    if (e.lengthComputable && window.updateHighlightedUpload) {
                        const pct = Math.round((e.loaded / e.total) * 92);
                        window.updateHighlightedUpload(pct, `Uploading references (${pct}%)…`);
                    }
                };
            }

            xhr.onload = function() {
                try {
                    const res = JSON.parse(xhr.responseText || '{}');
                    if (xhr.status >= 200 && xhr.status < 300 && res.success) {
                        if (hasFiles && window.updateHighlightedUpload) {
                            window.updateHighlightedUpload(100, 'Finishing up…');
                        }
                        setTimeout(() => {
                            if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                            resolve(res);
                        }, 250);
                    } else {
                        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                        reject(new Error(res.message || 'Failed to attach references.'));
                    }
                } catch(e) {
                    if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                    reject(e);
                }
            };

            xhr.onerror = function() {
                if (window.hideHighlightedUpload) window.hideHighlightedUpload();
                reject(new Error('Network error while uploading references.'));
            };

            xhr.send(fd);
        });

        // Refresh task from server to get parsed reference URLs & S3 files
        const freshRes = await fetch(`/deliverables/${taskId}`, {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        });
        if (freshRes.ok) {
            const freshData = await freshRes.json();
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].reference_files_list = extractReferenceFiles(freshData);
                campaignDeliverablesData[taskId].reference_urls_list = extractReferenceUrls(freshData);
                renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
            }
        }

        window.dispatchEvent(new CustomEvent('toast', { detail: { message: 'References attached successfully', type: 'success' } }));
    } catch (err) {
        console.error('Error attaching references:', err);
        if (window.hideHighlightedUpload) window.hideHighlightedUpload();
        alert(err.message || 'Network error while uploading references.');
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<span>Upload & Attach</span>';
        }
    }
}

// Activity & History Tab Switcher
function switchCampaignHistoryTab(tab) {
    window.currentCampaignHistoryTab = tab;
    const tabs = ['approvals', 'revisions', 'reassignments'];
    tabs.forEach(t => {
        const btn = document.getElementById('campaignHistoryTabBtn-' + t);
        const panel = document.getElementById('campaignHistoryPanel-' + t);
        if (btn) {
            if (t === tab) btn.classList.add('active');
            else btn.classList.remove('active');
        }
        if (panel) {
            panel.style.display = (t === tab) ? 'block' : 'none';
        }
    });
}

// Status Transition from Detail Modal
async function transitionDeliverableStatus(taskId, targetStatus) {
    const card = document.getElementById('kanban-card-' + taskId);
    const oldStatus = (card ? card.getAttribute('data-status') : null) || campaignDeliverablesData[taskId]?.status || 'To Do';
    if (oldStatus === targetStatus) return;

    const task = campaignDeliverablesData[taskId] || null;
    const currentUserId = Number(kanbanCurrentUserId);
    const userRole = (kanbanCurrentUserRole || '').toLowerCase().trim();
    const isAdmin = Boolean(kanbanIsAdmin || ['admin', 'owner', 'operations manager'].includes(userRole));
    const isBrandManager = Boolean(userRole === 'brand manager' || (kanbanProjectBrandManagerId && Number(kanbanProjectBrandManagerId) === currentUserId));
    const isAssignee = Boolean(currentUserId && task && (
        (task.writer_id && Number(task.writer_id) === currentUserId) || 
        (task.designer_id && Number(task.designer_id) === currentUserId)
    ));
    const isDesignatedApprover = Boolean(currentUserId && (
        (task && task.approver_id && Number(task.approver_id) === currentUserId) ||
        (kanbanProjectExplicitApproverId && Number(kanbanProjectExplicitApproverId) === currentUserId) ||
        ['approver', 'approver coordinator'].includes(userRole)
    ));
    const canAccessQuickActions = Boolean(isAdmin || isBrandManager || isAssignee || isDesignatedApprover);

    if (!canAccessQuickActions) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Only assigned users, brand managers, and administrators have access to quick actions.', type: 'error' } 
        }));
        return;
    }

    const normOld = (oldStatus || '').toLowerCase().trim();
    const normTarget = (targetStatus || '').toLowerCase().trim();
    const isFromToDo = ['to do', 'todo'].includes(normOld);
    const isToProgress = ['in progress', 'progress'].includes(normTarget);
    const isTargetToDo = ['to do', 'todo'].includes(normTarget);
    const isFromProgress = ['in progress', 'progress'].includes(normOld);
    const isOldApproval = ['approval stage', 'approval', 'review', 'under review'].includes(normOld);

    if (isOldApproval && !(isDesignatedApprover || isBrandManager || isAdmin)) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Only an approver, brand manager, or administrator can approve or return deliverables in the approval stage.', type: 'error' } 
        }));
        return;
    }

    if ((isFromToDo || isFromProgress) && !(isAssignee || isBrandManager || isAdmin)) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Only the assigned user, brand manager, or administrator can move this deliverable.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 1: Deliverables in To Do can ONLY move to In Progress
    if (isFromToDo && !isToProgress) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables in To Do can only be moved to In Progress.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 1b: Outline deliverable with coordinator cannot move to In Progress until designer is assigned
    const cardNeedsDesigner = card ? (card.getAttribute('data-needs-designer') === '1') : false;
    if (isToProgress && cardNeedsDesigner) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Please assign a designer before moving this deliverable to In Progress.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 2: Deliverables cannot be moved back to To Do
    if (isTargetToDo) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables cannot be moved back to To Do.', type: 'error' } 
        }));
        return;
    }

    // Flow Rule 3: Deliverables can ONLY move to Complete / Done from Approval Stage
    const isTargetDone = ['done', 'completed', 'complete'].includes(normTarget);
    if (isTargetDone && !isOldApproval) {
        window.dispatchEvent(new CustomEvent('toast', { 
            detail: { message: 'Deliverables in In Progress cannot be marked as complete directly. They must go through the Approval Stage first.', type: 'error' } 
        }));
        return;
    }

    const isTargetApproval = ['Approval Stage', 'Approval', 'Review'].includes(targetStatus);
    const currentApproverId = card ? card.getAttribute('data-approver-id') : null;
    const hasApprover = Boolean(currentApproverId && currentApproverId !== 'null' && currentApproverId !== '0' && currentApproverId.trim() !== '');
    const hasFile = card ? (card.getAttribute('data-has-file') === 'true') : false;

    if (isTargetApproval) {
        if (!hasFile && !kanbanIsAdmin) {
            closeCampaignDetailsModal();
            openUploadDeliverableModal(taskId, targetStatus, oldStatus, card);
            return;
        }
        closeCampaignDetailsModal();
        openAssignApproverModal(taskId, targetStatus, oldStatus, card);
        return;
    }

    if (['Approval Stage', 'Approval', 'Review', 'Under Review'].includes(oldStatus)) {
        if (targetStatus === 'To Do' || targetStatus === 'In Progress') {
            openRevisionPromptModal(taskId, 'In Progress', oldStatus, card);
            return;
        }
    }

    const taskTitle = (card && card.querySelector('#card-view-title-' + taskId)?.textContent?.trim())
        || (campaignDeliverablesData[taskId]?.title)
        || 'Deliverable';
    const displayTarget = (targetStatus === 'Done') ? 'Completed' : targetStatus;
    const displayOld = (oldStatus === 'Done') ? 'Completed' : oldStatus;

    let confirmTitle = 'Move Deliverable?';
    let confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>${displayTarget}</strong>?`;
    let confirmBtnText = `Yes, Move`;
    let confirmType = 'info';

    if (targetStatus === 'Done') {
        confirmTitle = 'Complete Deliverable?';
        confirmMessage = `Are you sure you want to mark <strong>"${escapeHtml(taskTitle)}"</strong> as completed?`;
        confirmBtnText = 'Yes, Complete';
        confirmType = 'success';
    } else if (targetStatus === 'Approval Stage') {
        confirmTitle = 'Submit to Approval?';
        confirmMessage = `Are you sure you want to move <strong>"${escapeHtml(taskTitle)}"</strong> to <strong>Approval Stage</strong>?`;
        confirmBtnText = 'Yes, Submit';
        confirmType = 'info';
    }

    let confirmed = false;
    if (typeof window.customConfirm === 'function') {
        confirmed = await window.customConfirm({
            title: confirmTitle,
            message: confirmMessage,
            confirmText: confirmBtnText,
            cancelText: 'Cancel',
            isDanger: false,
            type: confirmType
        });
    } else {
        confirmed = window.confirm(`Move "${taskTitle}" to ${displayTarget}?`);
    }

    if (!confirmed) return;

    await executeKanbanMove(taskId, targetStatus, oldStatus, card, { approver_id: currentApproverId });

    if (campaignDeliverablesData[taskId]) {
        campaignDeliverablesData[taskId].status = targetStatus;
        renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
    }
}

// Collapse card editor or inline creator on click outside
document.addEventListener('click', function(event) {
    if (isDraggingKanbanCard) return;

    // 1. Deliverable Card Editor: Collapse on click outside
    if (currentlyEditingCardId && currentlyEditingCardId !== justOpenedCardId) {
        const card = document.getElementById('kanban-card-' + currentlyEditingCardId);
        if (card && !card.contains(event.target)) {
            toggleCardEditor(currentlyEditingCardId, false);
        }
    }

    // 2. Inline Task Creator: Close on click outside
    ['todo', 'inprogress', 'approval', 'complete'].forEach(colKey => {
        if (justOpenedInlineCreator === colKey) return;
        const creator = document.getElementById('inline-creator-' + colKey);
        const btn = document.getElementById('btn-open-creator-' + colKey);
        if (creator && creator.style.display !== 'none') {
            if (!creator.contains(event.target) && (!btn || !btn.contains(event.target))) {
                closeInlineCreator(colKey);
            }
        }
    });
});

let currentReassignTaskId = null;

function setCampaignReassignPreset(preset) {
    const el = document.getElementById('campaignReassignReason');
    if (el) {
        el.value = preset;
        el.focus();
    }
}

function openCampaignReassignModal(taskId) {
    const task = campaignDeliverablesData[taskId] || null;
    if (!canUserReassignDeliverable(task)) {
        window.dispatchEvent(new CustomEvent('toast', {
            detail: { message: 'Only an Approver, Brand Manager, Coordinator, or Administrator can reassign deliverables.', type: 'warning' }
        }));
        return;
    }
    currentReassignTaskId = taskId;
    const overlay = document.getElementById('campaignReassignModalOverlay');
    if (!overlay) return;

    const card = document.getElementById('kanban-card-' + taskId);
    const title = (card ? card.querySelector('#card-view-title-' + taskId)?.textContent : null) || task?.title || 'Deliverable';
    const currentName = task?.assignee_name || (card ? card.querySelector('#card-view-assignee-badge-' + taskId)?.textContent?.trim() : null) || 'Unassigned';

    const pType = (task?.post_type || '').toLowerCase().trim();
    const isOutline = (pType === 'outlines' || pType === 'outline');
    const isAssigningDesigner = isOutline && (!task?.designer_id || task?.approval_stage === 'Coordinator');

    const headerTitleEl = document.getElementById('campaignReassignHeaderTitle');
    if (headerTitleEl) {
        headerTitleEl.textContent = isAssigningDesigner ? 'Assign Designer' : 'Reassign Deliverable';
    }

    const titleEl = document.getElementById('campaignReassignTaskTitle');
    if (titleEl) titleEl.textContent = title;

    const currentNameEl = document.getElementById('campaignReassignCurrentName');
    if (currentNameEl) currentNameEl.textContent = currentName;

    const reasonEl = document.getElementById('campaignReassignReason');
    if (reasonEl) {
        reasonEl.value = isAssigningDesigner ? 'Assigned to designer for artwork production' : '';
    }

    const sel = document.getElementById('campaignReassignSelect');
    if (sel) {
        sel.innerHTML = `<option value="">Select ${isAssigningDesigner ? 'designer' : 'team member'}…</option>`;
        if (Array.isArray(kanbanSelectableUsers)) {
            const sortedUsers = isAssigningDesigner
                ? [...kanbanSelectableUsers].sort((a, b) => {
                    const aDes = (a.role || '').toLowerCase() === 'designer';
                    const bDes = (b.role || '').toLowerCase() === 'designer';
                    return bDes - aDes;
                })
                : kanbanSelectableUsers;

            sortedUsers.forEach(u => {
                sel.innerHTML += `<option value="${u.id}">${escapeHtml(u.name)} (${escapeHtml(u.role)})</option>`;
            });
        }
        sel.value = '';
    }

    const desDeadlineWrapper = document.getElementById('campaignReassignDesignerDeadlineWrapper');
    const desDeadlineInput = document.getElementById('campaignReassignDesignerDeadline');
    if (desDeadlineWrapper && desDeadlineInput) {
        if (isOutline || isAssigningDesigner) {
            desDeadlineWrapper.style.display = 'block';
            let initialDesDeadline = '';
            if (task?.designer_deadline) {
                initialDesDeadline = task.designer_deadline.split('T')[0];
            } else if (task?.deadline) {
                initialDesDeadline = task.deadline.split('T')[0];
            }
            desDeadlineInput.value = initialDesDeadline;
        } else {
            desDeadlineWrapper.style.display = 'none';
            desDeadlineInput.value = '';
        }
    }

    overlay.style.display = 'flex';
}

function closeCampaignReassignModal() {
    const overlay = document.getElementById('campaignReassignModalOverlay');
    if (overlay) overlay.style.display = 'none';
    currentReassignTaskId = null;
}

async function submitCampaignReassignment(btn) {
    if (!currentReassignTaskId) return;
    const taskId = currentReassignTaskId;

    const sel = document.getElementById('campaignReassignSelect');
    const newUserId = sel ? sel.value : '';
    const reasonEl = document.getElementById('campaignReassignReason');
    const reason = reasonEl ? reasonEl.value.trim() : '';

    if (!newUserId) {
        alert('Please select a team member to reassign this deliverable to.');
        if (sel) sel.focus();
        return;
    }

    if (!reason) {
        alert('Please enter a reason for this reassignment.');
        if (reasonEl) reasonEl.focus();
        return;
    }

    const desDlInput = document.getElementById('campaignReassignDesignerDeadline');
    const desDlVal = (desDlInput && desDlInput.parentElement?.style.display !== 'none') ? (desDlInput.value || null) : null;

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span>Reassigning…</span>';
    }

    try {
        const response = await fetch(`/deliverables/${taskId}/reassign-writer`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
            body: JSON.stringify({
                writer_id: newUserId,
                reason: reason,
                designer_deadline: desDlVal,
                reassign_subtasks: false,
            })
        });

        const result = await response.json();
        if (response.ok && result.success) {
            closeCampaignReassignModal();

            const newName = result.writer_name || result.assignee_name || 'Assigned';

            // 1. Update campaignDeliverablesData cache
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].assignee_name = newName;
                if (result.designer_id) campaignDeliverablesData[taskId].designer_id = result.designer_id;
                if (result.approval_stage) campaignDeliverablesData[taskId].approval_stage = result.approval_stage;
                if (result.status) campaignDeliverablesData[taskId].status = result.status;
                if (result.designer_deadline) {
                    campaignDeliverablesData[taskId].designer_deadline = result.designer_deadline;
                    campaignDeliverablesData[taskId].designer_deadline_formatted = result.designer_deadline_formatted;
                }
                campaignDeliverablesData[taskId].writer_id = newUserId;
                if (!Array.isArray(campaignDeliverablesData[taskId].reassignments_history)) {
                    campaignDeliverablesData[taskId].reassignments_history = [];
                }
                if (result.reassignment) {
                    campaignDeliverablesData[taskId].reassignments_history.unshift(result.reassignment);
                }
            }

            // 2. Update card view elements
            updateCardViewElements(taskId, {
                assignee_name: newName,
                writer_id: newUserId,
                designer_id: result.designer_id,
                designer_deadline: result.designer_deadline,
                designer_deadline_formatted: result.designer_deadline_formatted,
                approval_stage: result.approval_stage,
                status: result.status
            });

            // 3. Update card editor elements
            const cardWriterSel = document.getElementById('card-input-writer-' + taskId);
            if (cardWriterSel) {
                cardWriterSel.value = newUserId;
                cardWriterSel.setAttribute('data-original-writer-id', newUserId);
            }
            const reasonRow = document.getElementById('card-reassign-reason-row-' + taskId);
            if (reasonRow) reasonRow.style.display = 'none';

            // 4. If detail modal is open, re-render it
            const detailModal = document.getElementById('campaignDetailsModalOverlay');
            if (detailModal && detailModal.style.display !== 'none' && detailModal.dataset.currentTaskId == taskId) {
                renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
            }

            window.dispatchEvent(new CustomEvent('toast', {
                detail: { message: result.message || `Reassigned deliverable to ${newName}.`, type: 'success' }
            }));
        } else {
            alert(result.message || 'Failed to reassign deliverable.');
        }
    } catch (err) {
        console.error('Error reassigning deliverable:', err);
        alert('Network error while reassigning deliverable.');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<span>Confirm Reassignment</span>';
        }
    }
}

let currentFurtherApproverTaskId = null;

function openCampaignFurtherApproverModal(taskId) {
    const task = campaignDeliverablesData[taskId] || null;
    const currentUserId = Number(kanbanCurrentUserId);
    const userRole = (kanbanCurrentUserRole || '').toLowerCase().trim();
    const isAdmin = Boolean(kanbanIsAdmin || ['admin', 'owner', 'operations manager'].includes(userRole));
    const isBrandManager = Boolean(userRole === 'brand manager' || (kanbanProjectBrandManagerId && Number(kanbanProjectBrandManagerId) === currentUserId));
    const isDesignatedApprover = Boolean(currentUserId && (
        (task && task.approver_id && Number(task.approver_id) === currentUserId) ||
        (kanbanProjectExplicitApproverId && Number(kanbanProjectExplicitApproverId) === currentUserId) ||
        ['approver', 'approver coordinator'].includes(userRole)
    ));

    if (!isAdmin && !isBrandManager && !isDesignatedApprover) {
        window.dispatchEvent(new CustomEvent('toast', {
            detail: { message: 'Only the assigned approver or project managers can send deliverables to a further approver.', type: 'warning' }
        }));
        return;
    }

    currentFurtherApproverTaskId = taskId;
    const overlay = document.getElementById('campaignFurtherApproverModalOverlay');
    if (!overlay) return;

    const card = document.getElementById('kanban-card-' + taskId);
    const title = (card ? card.querySelector('#card-view-title-' + taskId)?.textContent : null) || task?.title || 'Deliverable';
    const currentApproverName = task?.approver_name || (card ? card.getAttribute('data-approver-name') : null) || 'Unassigned';

    const titleEl = document.getElementById('campaignFurtherApproverTaskTitle');
    if (titleEl) titleEl.textContent = title;

    const currentApproverEl = document.getElementById('campaignFurtherApproverCurrentApprover');
    if (currentApproverEl) currentApproverEl.textContent = currentApproverName;

    const notesEl = document.getElementById('campaignFurtherApproverNotes');
    if (notesEl) notesEl.value = '';

    const sel = document.getElementById('campaignFurtherApproverSelect');
    if (sel) {
        sel.innerHTML = '<option value="">Select a Further Approver…</option>';
        const approverList = (Array.isArray(kanbanSelectableApprovers) && kanbanSelectableApprovers.length > 0)
            ? kanbanSelectableApprovers
            : (Array.isArray(kanbanSelectableUsers) ? kanbanSelectableUsers.filter(u => ['approver', 'approver coordinator', 'brand manager', 'operations manager', 'admin', 'owner'].includes((u.role || '').toLowerCase())) : []);

        approverList.forEach(u => {
            const isCurrent = (task && task.approver_id && Number(task.approver_id) === Number(u.id));
            sel.innerHTML += `<option value="${u.id}" ${isCurrent ? 'disabled style="opacity:0.5;"' : ''}>${escapeHtml(u.name)} (${escapeHtml(u.role)})${isCurrent ? ' - Current' : ''}</option>`;
        });
        sel.value = '';
    }

    overlay.style.display = 'flex';
}

function closeCampaignFurtherApproverModal() {
    const overlay = document.getElementById('campaignFurtherApproverModalOverlay');
    if (overlay) overlay.style.display = 'none';
    currentFurtherApproverTaskId = null;
}

async function submitCampaignFurtherApprover(btn) {
    if (!currentFurtherApproverTaskId) return;
    const taskId = currentFurtherApproverTaskId;

    const sel = document.getElementById('campaignFurtherApproverSelect');
    const furtherApproverId = sel ? sel.value : '';
    const notesEl = document.getElementById('campaignFurtherApproverNotes');
    const notes = notesEl ? notesEl.value.trim() : '';

    if (!furtherApproverId) {
        alert('Please select a Further Approver.');
        if (sel) sel.focus();
        return;
    }

    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<span>Sending…</span>';
    }

    try {
        const response = await fetch(`/deliverables/${taskId}/campaign-kanban/further-approve`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content'),
            },
            body: JSON.stringify({
                further_approver_id: furtherApproverId,
                notes: notes,
            })
        });

        const result = await response.json();
        if (response.ok && result.success) {
            closeCampaignFurtherApproverModal();

            const furtherApproverName = result.further_approver_name || (sel ? sel.options[sel.selectedIndex]?.text?.replace(/\s*\([^)]*\).*/, '') : 'Further Approver');
            const approverName = result.approver_name || (campaignDeliverablesData[taskId] ? campaignDeliverablesData[taskId].approver_name : 'Approver');
            const assigneeName = result.assignee_name || (campaignDeliverablesData[taskId] ? campaignDeliverablesData[taskId].assignee_name : null);

            // 1. Update campaignDeliverablesData cache
            if (campaignDeliverablesData[taskId]) {
                campaignDeliverablesData[taskId].further_approver_id = furtherApproverId;
                campaignDeliverablesData[taskId].further_approver_name = furtherApproverName;
                if (result.approver_name) campaignDeliverablesData[taskId].approver_name = result.approver_name;
                if (result.approver_id) campaignDeliverablesData[taskId].approver_id = result.approver_id;
                if (assigneeName) campaignDeliverablesData[taskId].assignee_name = assigneeName;
                campaignDeliverablesData[taskId].approval_stage = 'Further Approver';
                campaignDeliverablesData[taskId].status = 'Approval Stage';
            }

            // 2. Update card view elements
            updateCardViewElements(taskId, Object.assign({}, campaignDeliverablesData[taskId] || {}, {
                approver_id: campaignDeliverablesData[taskId]?.approver_id || result.approver_id,
                approver_name: approverName,
                further_approver_id: furtherApproverId,
                further_approver_name: furtherApproverName,
                approval_stage: 'Further Approver',
                status: 'Approval Stage'
            }));

            // 3. Update stage badge on card
            const stageBadge = document.getElementById('card-view-stage-' + taskId);
            if (stageBadge) {
                stageBadge.textContent = 'FURTHER APPROVER';
                stageBadge.style.display = 'inline-flex';
            }

            // 4. Update approver & further approver rows on card
            const approverLabelEl = document.getElementById('card-view-approver-label-' + taskId);
            if (approverLabelEl) {
                approverLabelEl.textContent = 'Approver';
            }
            const approverNameEl = document.getElementById('card-view-approver-name-' + taskId);
            if (approverNameEl && approverName) {
                approverNameEl.textContent = approverName;
                approverNameEl.style.color = 'var(--color-text-primary)';
            }
            const furtherApproverRow = document.getElementById('card-view-further-approver-row-' + taskId);
            if (furtherApproverRow) {
                furtherApproverRow.style.display = 'flex';
            }
            const furtherApproverNameEl = document.getElementById('card-view-further-approver-name-' + taskId);
            if (furtherApproverNameEl) {
                furtherApproverNameEl.textContent = furtherApproverName;
            }

            // 5. If detail modal is open for this task, refresh it
            const detailModal = document.getElementById('campaignDetailsModalOverlay');
            if (detailModal && detailModal.style.display !== 'none' && currentCampaignDetailsTaskId === taskId) {
                renderCampaignDetailsModalContent(campaignDeliverablesData[taskId]);
            }

            window.dispatchEvent(new CustomEvent('toast', {
                detail: { message: result.message || 'Deliverable sent to Further Approver.', type: 'success' }
            }));
        } else {
            alert(result.message || 'Failed to send deliverable to Further Approver.');
        }
    } catch (err) {
        console.error('Error sending to further approver:', err);
        alert('An unexpected error occurred. Please try again.');
    } finally {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = `
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                </svg>
                <span>Send to Further Approver</span>
            `;
        }
    }
}

// Escape key collapses card editor and closes inline creator / modals
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        const artworkModal = document.getElementById('artworkPreviewModal');
        if (artworkModal && artworkModal.style.display !== 'none') {
            closeArtworkPreviewModal();
            return;
        }
        closeCampaignDetailsModal();
        closeCampaignReassignModal();
        closeCampaignFurtherApproverModal();
        closeUploadDeliverableModal();
        closeAssignApproverModal();
        closeRevisionPromptModal();
        if (currentlyEditingCardId) {
            toggleCardEditor(currentlyEditingCardId, false);
        }
        ['todo', 'inprogress', 'approval', 'complete'].forEach(colKey => {
            const creator = document.getElementById('inline-creator-' + colKey);
            if (creator && creator.style.display !== 'none') {
                closeInlineCreator(colKey);
            }
        });
    }
});
</script>

{{-- Modal: Upload Deliverable File when moving to Approval Stage --}}
<div id="uploadDeliverableModal" 
     style="display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(0,0,0,0.55); backdrop-filter: blur(3px); padding: 16px;" 
     onclick="if(event.target === this) closeUploadDeliverableModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 14px; width: 100%; max-width: 460px; box-shadow: 0 20px 45px rgba(0,0,0,0.25); overflow: hidden;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border-primary); display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(59, 130, 246, 0.12); color: #2563eb; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                </div>
                <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: var(--color-text-primary);">Submit for Approval</h3>
            </div>
            <button type="button" onclick="closeUploadDeliverableModal()" style="background: transparent; border: none; cursor: pointer; color: var(--color-text-secondary); padding: 4px; border-radius: 6px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div style="padding: 20px; display: flex; flex-direction: column; gap: 14px;">
            <p style="margin: 0; font-size: 12.5px; color: var(--color-text-secondary); line-height: 1.4;">
                Please upload the completed deliverable file or design for <strong id="uploadDeliverableModalTaskTitle" style="color: var(--color-text-primary);">this deliverable</strong> before submitting to the Approval Stage.
            </p>
            
            {{-- File Upload Box --}}
            <div>
                <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 6px;">Deliverable File / Artwork</label>
                <label for="uploadDeliverableModalFileInput" 
                       style="display: flex; align-items: center; gap: 10px; padding: 12px 14px; border: 1.5px dashed rgba(16, 185, 129, 0.45); border-radius: 10px; cursor: pointer; background: rgba(16, 185, 129, 0.06); transition: border-color 0.15s;"
                       onmouseenter="this.style.borderColor='#10b981'" 
                       onmouseleave="this.style.borderColor='rgba(16, 185, 129, 0.45)'">
                    <svg width="20" height="20" fill="none" stroke="#10b981" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
                    <div style="flex: 1; min-width: 0;">
                        <div id="uploadDeliverableModalFileLabel" style="font-size: 12px; font-weight: 700; color: #10b981; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">Choose file(s)…</div>
                        <div style="font-size: 10px; color: var(--color-text-secondary); margin-top: 1px;">Upload images or files (multiple allowed)</div>
                    </div>
                    <input id="uploadDeliverableModalFileInput" type="file" multiple accept="image/*,video/*,application/pdf,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.rar,.txt" style="display: none;" onchange="if(this.files && this.files.length) { document.getElementById('uploadDeliverableModalFileLabel').textContent = Array.from(this.files).map(f => f.name).join(', '); }">
                </label>
            </div>

            {{-- Optional Approver Selection (if deliverable doesn't have an approver assigned yet) --}}
            <div id="uploadDeliverableApproverGroup" style="display: none;">
                <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 6px;">Assign Approver</label>
                <select id="uploadDeliverableApproverSelect" style="width: 100%; padding: 9px 12px; font-size: 13px; font-weight: 600; background: var(--color-bg-secondary); color: var(--color-text-primary); border: 1px solid var(--color-border-primary); border-radius: 8px; outline: none;">
                    <option value="">Choose an Approver…</option>
                </select>
            </div>
        </div>
        <div style="padding: 12px 20px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); display: flex; justify-content: flex-end; gap: 8px;">
            <button type="button" onclick="closeUploadDeliverableModal()" style="background: transparent; border: 1px solid var(--color-border-primary); padding: 7px 14px; font-size: 12px; font-weight: 600; border-radius: 8px; color: var(--color-text-primary); cursor: pointer;">
                Cancel
            </button>
            <button type="button" id="uploadDeliverableModalSubmitBtn" onclick="confirmUploadDeliverable()" style="background: #10b981; border: none; padding: 7px 16px; font-size: 12px; font-weight: 700; border-radius: 8px; color: #ffffff; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(16, 185, 129, 0.35);">
                <span>Upload & Submit to Approval</span>
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
            </button>
        </div>
    </div>
</div>

{{-- Modal: Assign Approver when moving to Approval Stage --}}
<div id="assignApproverModal" 
     style="display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(0,0,0,0.55); backdrop-filter: blur(3px); padding: 16px;" 
     onclick="if(event.target === this) closeAssignApproverModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 14px; width: 100%; max-width: 440px; box-shadow: 0 20px 45px rgba(0,0,0,0.25); overflow: hidden;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border-primary); display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(245, 158, 11, 0.12); color: #f59e0b; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                </div>
                <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: var(--color-text-primary);">Select Approver / Brand Manager</h3>
            </div>
            <button type="button" onclick="closeAssignApproverModal()" style="background: transparent; border: none; cursor: pointer; color: var(--color-text-secondary); padding: 4px; border-radius: 6px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div style="padding: 20px;">
            <p style="margin: 0 0 8px 0; font-size: 12.5px; color: var(--color-text-secondary); line-height: 1.4;">
                Select who will review and approve <strong id="assignApproverModalTaskTitle" style="color: var(--color-text-primary);">this deliverable</strong> in the Approval Stage:
            </p>
            <div style="margin-top: 12px;">
                <label style="display: block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); margin-bottom: 6px;">Approver / Brand Manager</label>
                <select id="assignApproverModalSelect" style="width: 100%; padding: 9px 12px; font-size: 13px; font-weight: 600; background: var(--color-bg-secondary); color: var(--color-text-primary); border: 1px solid var(--color-border-primary); border-radius: 8px; outline: none;">
                    <option value="">Choose an Approver…</option>
                </select>
            </div>
        </div>
        <div style="padding: 12px 20px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); display: flex; justify-content: flex-end; gap: 8px;">
            <button type="button" onclick="closeAssignApproverModal()" style="background: transparent; border: 1px solid var(--color-border-primary); padding: 7px 14px; font-size: 12px; font-weight: 600; border-radius: 8px; color: var(--color-text-primary); cursor: pointer;">
                Cancel
            </button>
            <button type="button" onclick="confirmAssignApprover()" style="background: #f59e0b; border: none; padding: 7px 16px; font-size: 12px; font-weight: 700; border-radius: 8px; color: #ffffff; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(245, 158, 11, 0.35);">
                <span>Submit to Approval</span>
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M14 5l7 7m0 0l-7 7m7-7H3"/></svg>
            </button>
        </div>
    </div>
</div>

{{-- Modal: Reassign Deliverable Assignee in Campaign Flow with Reason --}}
<div id="campaignReassignModalOverlay" 
     style="display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(0,0,0,0.6); backdrop-filter: blur(4px); padding: 16px;" 
     onclick="if(event.target === this) closeCampaignReassignModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 16px; width: 100%; max-width: 480px; box-shadow: 0 25px 60px -15px rgba(0,0,0,0.5); overflow: hidden; display: flex; flex-direction: column;">
        {{-- Header --}}
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border-primary); background: var(--color-bg-secondary); display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(59, 130, 246, 0.12); color: #3b82f6; display: flex; align-items: center; justify-content: center;">
                    <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/>
                    </svg>
                </div>
                <div>
                    <h3 id="campaignReassignHeaderTitle" style="margin: 0; font-size: 14.5px; font-weight: 800; color: #3b82f6; text-transform: uppercase; letter-spacing: 0.04em;">Reassign Deliverable</h3>
                    <div id="campaignReassignTaskTitle" style="font-size: 11.5px; color: var(--color-text-secondary); margin-top: 1px; max-width: 340px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">Deliverable</div>
                </div>
            </div>
            <button type="button" onclick="closeCampaignReassignModal()" style="background: transparent; border: none; cursor: pointer; color: var(--color-text-secondary); padding: 4px; border-radius: 6px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        {{-- Body --}}
        <div style="padding: 20px; display: flex; flex-direction: column; gap: 16px;">
            {{-- Current Assignee Info --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary); border-radius: 10px;">
                <span style="font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.05em;">Current Assignee</span>
                <span id="campaignReassignCurrentName" style="font-size: 12.5px; font-weight: 700; color: var(--color-text-primary);">Unassigned</span>
            </div>

            {{-- New Assignee Picker --}}
            <div>
                <label style="display: block; font-size: 11px; font-weight: 800; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 6px;">
                    New Assignee <span style="color: #ef4444;">*</span>
                </label>
                <select id="campaignReassignSelect" 
                        style="width: 100%; padding: 10px 12px; border-radius: 10px; border: 1.5px solid rgba(59,130,246,0.3); font-size: 13px; font-weight: 600; color: var(--color-text-primary); background: var(--color-bg-secondary); outline: none;">
                    <option value="">Select team member…</option>
                </select>
            </div>

            {{-- Designer Deadline (Visible for Outlines / when assigning designer) --}}
            <div id="campaignReassignDesignerDeadlineWrapper" style="display: none;">
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                    <label style="font-size: 11px; font-weight: 800; color: #ec4899; text-transform: uppercase; letter-spacing: 0.06em; display: inline-flex; align-items: center; gap: 4px;">
                        <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                        <span>Designer Deadline</span>
                    </label>
                    <span style="font-size: 10px; color: var(--color-text-secondary);">Deadline for designer to deliver work</span>
                </div>
                <input type="date" 
                       id="campaignReassignDesignerDeadline" 
                       style="width: 100%; box-sizing: border-box; padding: 10px 12px; border-radius: 10px; border: 1.5px solid rgba(236,72,153,0.35); font-size: 13px; font-weight: 600; color: var(--color-text-primary); background: var(--color-bg-secondary); outline: none;" 
                       onfocus="this.style.borderColor='#ec4899'" 
                       onblur="this.style.borderColor='rgba(236,72,153,0.35)'">
            </div>

            {{-- Reason Input with Presets --}}
            <div>
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                    <label style="font-size: 11px; font-weight: 800; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.06em;">
                        Reason for Reassignment <span style="color: #ef4444;">*</span>
                    </label>
                    <span style="font-size: 10px; color: var(--color-text-secondary);">Recorded in audit log</span>
                </div>
                <textarea id="campaignReassignReason" 
                          rows="3" 
                          placeholder="Provide the reason for reassigning this deliverable (e.g. Workload rebalancing, team member on leave, skill alignment)…" 
                          style="width: 100%; box-sizing: border-box; padding: 10px 12px; font-size: 12.5px; line-height: 1.45; background: var(--color-bg-secondary); color: var(--color-text-primary); border: 1.5px solid rgba(59,130,246,0.3); border-radius: 10px; outline: none; resize: vertical; font-family: inherit;"></textarea>

                {{-- Quick Presets --}}
                <div style="display: flex; align-items: center; gap: 6px; margin-top: 8px; flex-wrap: wrap;">
                    <span style="font-size: 10px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase;">Presets:</span>
                    <button type="button" onclick="setCampaignReassignPreset('Workload rebalancing')" style="background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #3b82f6; font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;">Workload rebalancing</button>
                    <button type="button" onclick="setCampaignReassignPreset('Team member on leave')" style="background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #3b82f6; font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;">Team member on leave</button>
                    <button type="button" onclick="setCampaignReassignPreset('Creative skill alignment')" style="background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #3b82f6; font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;">Creative skill alignment</button>
                    <button type="button" onclick="setCampaignReassignPreset('Priority deliverable shift')" style="background: rgba(59,130,246,0.08); border: 1px solid rgba(59,130,246,0.2); color: #3b82f6; font-size: 10.5px; font-weight: 600; padding: 2px 7px; border-radius: 5px; cursor: pointer;">Priority shift</button>
                </div>
            </div>
        </div>

        {{-- Footer --}}
        <div style="padding: 14px 20px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); display: flex; justify-content: flex-end; gap: 10px;">
            <button type="button" onclick="closeCampaignReassignModal()" style="background: transparent; border: 1px solid var(--color-border-primary); padding: 8px 16px; font-size: 12px; font-weight: 700; border-radius: 8px; color: var(--color-text-primary); cursor: pointer;">
                Cancel
            </button>
            <button type="button" id="campaignReassignSubmitBtn" onclick="submitCampaignReassignment(this)" style="background: #2563eb; border: none; padding: 8px 20px; font-size: 12px; font-weight: 800; border-radius: 8px; color: #ffffff; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 8px rgba(37,99,235,0.35);">
                <span>Confirm Reassignment</span>
            </button>
        </div>
    </div>
</div>

{{-- Modal: Send to Further Approver in Campaign & Pitch Flows --}}
<div id="campaignFurtherApproverModalOverlay" 
     style="display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(0,0,0,0.6); backdrop-filter: blur(4px); padding: 16px;" 
     onclick="if(event.target === this) closeCampaignFurtherApproverModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 16px; width: 100%; max-width: 480px; box-shadow: 0 25px 60px -15px rgba(0,0,0,0.5); overflow: hidden; display: flex; flex-direction: column;">
        {{-- Header --}}
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border-primary); background: var(--color-bg-secondary); display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 10px;">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(139, 92, 246, 0.12); color: #8b5cf6; display: flex; align-items: center; justify-content: center;">
                    <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                    </svg>
                </div>
                <div>
                    <h3 style="margin: 0; font-size: 14.5px; font-weight: 800; color: #8b5cf6; text-transform: uppercase; letter-spacing: 0.04em;">Send to Further Approver</h3>
                    <div id="campaignFurtherApproverTaskTitle" style="font-size: 11.5px; color: var(--color-text-secondary); margin-top: 1px; max-width: 340px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">Deliverable</div>
                </div>
            </div>
            <button type="button" onclick="closeCampaignFurtherApproverModal()" style="background: transparent; border: none; cursor: pointer; color: var(--color-text-secondary); padding: 4px; border-radius: 6px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>

        {{-- Body --}}
        <div style="padding: 20px; display: flex; flex-direction: column; gap: 16px;">
            {{-- Current Approver Info --}}
            <div style="display: flex; align-items: center; justify-content: space-between; padding: 10px 14px; background: var(--color-bg-secondary); border: 1px solid var(--color-border-primary); border-radius: 10px;">
                <span style="font-size: 11px; font-weight: 700; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.05em;">Current Approver</span>
                <span id="campaignFurtherApproverCurrentApprover" style="font-size: 12.5px; font-weight: 700; color: var(--color-text-primary);">Unassigned</span>
            </div>

            {{-- Further Approver Select --}}
            <div>
                <label style="display: block; font-size: 11px; font-weight: 800; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.06em; margin-bottom: 6px;">
                    Select Further Approver <span style="color: #ef4444;">*</span>
                </label>
                <select id="campaignFurtherApproverSelect" 
                        style="width: 100%; padding: 10px 12px; border-radius: 10px; border: 1.5px solid rgba(139,92,246,0.3); font-size: 13px; font-weight: 600; color: var(--color-text-primary); background: var(--color-bg-secondary); outline: none;">
                    <option value="">Select a Further Approver…</option>
                </select>
                <span style="font-size: 10.5px; color: var(--color-text-secondary); margin-top: 4px; display: block;">The deliverable will remain in Approval Stage and appear on the selected approver's dashboard.</span>
            </div>

            {{-- Notes / Instructions --}}
            <div>
                <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 6px;">
                    <label style="font-size: 11px; font-weight: 800; color: var(--color-text-secondary); text-transform: uppercase; letter-spacing: 0.06em;">
                        Approval Notes / Context <span style="font-size: 10px; font-weight: 500; color: var(--color-text-secondary); text-transform: none;">(Optional)</span>
                    </label>
                    <span style="font-size: 10px; color: var(--color-text-secondary);">Logged to history</span>
                </div>
                <textarea id="campaignFurtherApproverNotes" 
                          rows="3" 
                          placeholder="Add any context or specific areas you want the further approver to review…" 
                          style="width: 100%; box-sizing: border-box; padding: 10px 12px; font-size: 12.5px; line-height: 1.45; background: var(--color-bg-secondary); color: var(--color-text-primary); border: 1.5px solid rgba(139,92,246,0.3); border-radius: 10px; outline: none; resize: vertical; font-family: inherit;"></textarea>
            </div>
        </div>

        {{-- Footer --}}
        <div style="padding: 14px 20px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); display: flex; justify-content: flex-end; gap: 10px;">
            <button type="button" onclick="closeCampaignFurtherApproverModal()" style="background: transparent; border: 1px solid var(--color-border-primary); padding: 8px 16px; font-size: 12px; font-weight: 700; border-radius: 8px; color: var(--color-text-primary); cursor: pointer;">
                Cancel
            </button>
            <button type="button" id="campaignFurtherApproverSubmitBtn" onclick="submitCampaignFurtherApprover(this)" style="background: #8b5cf6; border: none; padding: 8px 20px; font-size: 12px; font-weight: 800; border-radius: 8px; color: #ffffff; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 8px rgba(139,92,246,0.35);">
                <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M13 7l5 5m0 0l-5 5m5-5H6"/>
                </svg>
                <span>Send to Further Approver</span>
            </button>
        </div>
    </div>
</div>

{{-- Modal: Send Back for Revisions --}}
<div id="revisionPromptModal" 
     style="display: none; position: fixed; inset: 0; z-index: 99999; align-items: center; justify-content: center; background: rgba(0,0,0,0.55); backdrop-filter: blur(3px); padding: 16px;" 
     onclick="if(event.target === this) closeRevisionPromptModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 14px; width: 100%; max-width: 440px; box-shadow: 0 20px 45px rgba(0,0,0,0.25); overflow: hidden;">
        <div style="padding: 16px 20px; border-bottom: 1px solid var(--color-border-primary); display: flex; align-items: center; justify-content: space-between;">
            <div style="display: flex; align-items: center; gap: 8px;">
                <div style="width: 28px; height: 28px; border-radius: 8px; background: rgba(239, 68, 68, 0.12); color: #ef4444; display: flex; align-items: center; justify-content: center;">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
                </div>
                <h3 style="margin: 0; font-size: 14px; font-weight: 700; color: var(--color-text-primary);">Send Back for Revisions</h3>
            </div>
            <button type="button" id="revisionPromptCloseXBtn" onclick="closeRevisionPromptModal()" style="background: transparent; border: none; cursor: pointer; color: var(--color-text-secondary); padding: 4px; border-radius: 6px;">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
        <div style="padding: 20px;">
            <p style="margin: 0 0 10px 0; font-size: 12.5px; color: var(--color-text-secondary); line-height: 1.4;">
                Returning <strong id="revisionPromptTaskTitle" style="color: var(--color-text-primary);">this deliverable</strong> to the assignee for revisions in <strong>In Progress</strong>. Add feedback or instructions (optional):
            </p>
            <div>
                <textarea id="revisionPromptInstructions" 
                          rows="3" 
                          placeholder="Describe the changes or revisions required…" 
                          style="width: 100%; padding: 10px 12px; font-size: 12.5px; line-height: 1.4; background: var(--color-bg-secondary); color: var(--color-text-primary); border: 1px solid var(--color-border-primary); border-radius: 8px; outline: none; resize: vertical;"></textarea>
            </div>
        </div>
        <div style="padding: 12px 20px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); display: flex; justify-content: flex-end; gap: 8px;">
            <button type="button" id="revisionPromptCancelBtn" onclick="closeRevisionPromptModal()" style="background: transparent; border: 1px solid var(--color-border-primary); padding: 7px 14px; font-size: 12px; font-weight: 600; border-radius: 8px; color: var(--color-text-primary); cursor: pointer;">
                Cancel
            </button>
            <button type="button" id="revisionPromptSubmitBtn" onclick="confirmRevisionPrompt()" style="background: #ef4444; border: none; padding: 7px 16px; font-size: 12px; font-weight: 700; border-radius: 8px; color: #ffffff; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; box-shadow: 0 2px 6px rgba(239, 68, 68, 0.35);">
                <span>Request Revision</span>
                <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
            </button>
        </div>
    </div>
</div>

{{-- Modal: In-Page Deliverable Artwork / Work Preview with Download Option Inside --}}
<div id="artworkPreviewModal" 
     style="display: none; position: fixed; inset: 0; z-index: 100000; align-items: center; justify-content: center; background: rgba(0,0,0,0.7); backdrop-filter: blur(5px); padding: 16px;" 
     onclick="if(event.target === this) closeArtworkPreviewModal()">
    <div style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); border-radius: 14px; width: 100%; max-width: 900px; max-height: 92vh; display: flex; flex-direction: column; box-shadow: 0 25px 60px rgba(0,0,0,0.4); overflow: hidden;">
        {{-- Modal Header --}}
        <div style="padding: 12px 18px; border-bottom: 1px solid var(--color-border-primary); display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-shrink: 0; background: var(--color-bg-secondary);">
            <div style="display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1;">
                <div style="width: 32px; height: 32px; border-radius: 8px; background: rgba(59, 130, 246, 0.12); color: #2563eb; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                    <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                </div>
                <div style="min-width: 0; flex: 1;">
                    <h3 id="artworkPreviewTitle" style="margin: 0; font-size: 14px; font-weight: 700; color: var(--color-text-primary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">Deliverable File Preview</h3>
                    <div id="artworkPreviewMeta" style="font-size: 11px; color: var(--color-text-secondary); margin-top: 1px;">Uploaded Deliverable Work</div>
                </div>
            </div>
            <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
                {{-- Download Button Inside the Popup --}}
                <a id="artworkPreviewDownloadBtn" 
                   href="#" 
                   download 
                   style="display: inline-flex; align-items: center; gap: 6px; padding: 7px 15px; border-radius: 8px; background: #10b981; color: #ffffff; font-size: 12px; font-weight: 700; text-decoration: none; box-shadow: 0 2px 6px rgba(16,185,129,0.3); transition: all 0.15s ease;"
                   onmouseover="this.style.background='#059669'" 
                   onmouseout="this.style.background='#10b981'"
                   title="Download this file">
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                    <span>Download</span>
                </a>
                <button type="button" 
                        onclick="closeArtworkPreviewModal()" 
                        style="background: transparent; border: 1px solid var(--color-border-primary); cursor: pointer; color: var(--color-text-secondary); width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; transition: all 0.15s;"
                        onmouseover="this.style.color='var(--color-text-primary)'; this.style.borderColor='var(--color-text-primary)';"
                        onmouseout="this.style.color='var(--color-text-secondary)'; this.style.borderColor='var(--color-border-primary)';"
                        title="Close (Esc)">
                    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
        </div>
        
        {{-- Modal Content / Preview Area --}}
        <div id="artworkPreviewContent" style="padding: 16px; overflow: auto; flex: 1; display: flex; align-items: center; justify-content: center; min-height: 260px; background: var(--color-bg-primary);">
            {{-- Dynamic content injected here --}}
        </div>
    </div>
</div>

{{-- Full Page View: Deliverable Brief, References, Revision History & Stage Progression --}}
<style>
/* Campaign Deliverable Details Modal Styles */
#campaignDetailsModalOverlay {
    --canvas-bg: #F8FAFC;
    --card-bg: #FFFFFF;
    --card-border: #E2E8F0;
    --card-shadow: 0 1px 3px rgba(0, 0, 0, 0.04), 0 1px 2px rgba(0, 0, 0, 0.02);
    --subcard-bg: #F8FAFC;
    --subcard-border: #E2E8F0;
}
.dark #campaignDetailsModalOverlay {
    --canvas-bg: #0F172A;
    --card-bg: #1E293B;
    --card-border: rgba(255, 255, 255, 0.08);
    --card-shadow: 0 4px 20px rgba(0, 0, 0, 0.35);
    --subcard-bg: #0F172A;
    --subcard-border: rgba(255, 255, 255, 0.07);
}

.cd-detail-card {
    background: var(--card-bg) !important;
    border: 1px solid var(--card-border) !important;
    border-radius: 14px !important;
    box-shadow: var(--card-shadow) !important;
    padding: 18px 20px !important;
    display: flex !important;
    flex-direction: column !important;
    gap: 14px !important;
    transition: border-color 0.15s, box-shadow 0.15s;
}

.cd-detail-subcard {
    background: var(--subcard-bg) !important;
    border: 1px solid var(--subcard-border) !important;
    border-radius: 10px !important;
    padding: 12px 14px !important;
}

.cd-history-tab-btn {
    border: none !important;
    background: transparent !important;
    padding: 6px 12px !important;
    font-size: 11px !important;
    font-weight: 700 !important;
    border-radius: 7px !important;
    cursor: pointer !important;
    color: var(--color-text-secondary) !important;
    transition: all 0.15s !important;
    display: inline-flex !important;
    align-items: center !important;
    gap: 6px !important;
}
.cd-history-tab-btn.active {
    background: var(--card-bg) !important;
    color: var(--color-text-primary) !important;
    box-shadow: 0 1px 3px rgba(0, 0, 0, 0.1) !important;
}
.dark .cd-history-tab-btn.active {
    background: rgba(255, 255, 255, 0.12) !important;
    color: #ffffff !important;
}

.cd-btn-primary {
    background: #2563EB !important;
    color: #FFFFFF !important;
    border: none !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    padding: 8px 16px !important;
    border-radius: 8px !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
    transition: all 0.15s !important;
    box-shadow: 0 1px 3px rgba(37, 99, 235, 0.25) !important;
}
.cd-btn-primary:hover {
    background: #1D4ED8 !important;
}
.cd-btn-success {
    background: #10B981 !important;
    color: #FFFFFF !important;
    border: none !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    padding: 8px 16px !important;
    border-radius: 8px !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
    transition: all 0.15s !important;
    box-shadow: 0 1px 3px rgba(16, 185, 129, 0.25) !important;
}
.cd-btn-success:hover {
    background: #059669 !important;
}
.cd-btn-danger {
    background: rgba(239, 68, 68, 0.12) !important;
    color: #EF4444 !important;
    border: 1px solid rgba(239, 68, 68, 0.3) !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    padding: 8px 16px !important;
    border-radius: 8px !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
    transition: all 0.15s !important;
}
.cd-btn-danger:hover {
    background: rgba(239, 68, 68, 0.2) !important;
}
.cd-btn-outline {
    background: transparent !important;
    color: var(--color-text-primary) !important;
    border: 1px solid var(--card-border) !important;
    font-size: 12px !important;
    font-weight: 700 !important;
    padding: 8px 16px !important;
    border-radius: 8px !important;
    cursor: pointer !important;
    display: inline-flex !important;
    align-items: center !important;
    justify-content: center !important;
    gap: 6px !important;
    transition: all 0.15s !important;
}
.cd-btn-outline:hover {
    border-color: #2563EB !important;
    color: #2563EB !important;
}

@media (max-width: 1024px) {
    .campaign-detail-layout {
        grid-template-columns: 1fr !important;
        gap: 20px !important;
    }
}
</style>

<div id="campaignDetailsModalOverlay" 
     style="display: none; position: fixed; inset: 0; z-index: 99990; width: 100vw; height: 100vh; background: var(--canvas-bg); flex-direction: column; overflow: hidden;">
    <div id="campaignDeliverableDetailsModal" 
         style="background: var(--canvas-bg); width: 100%; height: 100%; display: flex; flex-direction: column; overflow: hidden;">
        
        {{-- Full Page Top Navigation Bar (Single Compact Header Line) --}}
        <div style="padding: 10px 28px; border-bottom: 1px solid var(--color-border-primary); background: var(--color-bg-secondary); flex-shrink: 0;">
            <div style="max-width: 1400px; margin: 0 auto; display: flex; align-items: center; justify-content: space-between; gap: 16px;">
                
                {{-- Left: Back to Board Button + Divider + Title + Badges all in one line --}}
                <div style="display: flex; align-items: center; gap: 12px; min-width: 0; flex: 1;">
                    <button type="button" 
                            onclick="closeCampaignDetailsModal()" 
                            style="background: var(--color-bg-primary); border: 1.5px solid var(--color-border-primary); color: var(--color-text-primary); font-size: 12px; font-weight: 700; padding: 6px 12px; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all 0.15s; flex-shrink: 0;"
                            onmouseover="this.style.borderColor='#2563eb'; this.style.color='#2563eb';"
                            onmouseout="this.style.borderColor='var(--color-border-primary)'; this.style.color='var(--color-text-primary)';"
                            title="Back to Kanban Board (Esc)">
                        <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                        <span>Back to Board</span>
                    </button>

                    <div style="width: 1px; height: 20px; background: var(--color-border-primary); flex-shrink: 0;"></div>

                    <h1 id="campaignModalTitle" style="margin: 0; font-size: 17px; font-weight: 900; color: var(--color-text-primary); line-height: 1.25; letter-spacing: -0.015em; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 360px; flex-shrink: 1;" title="Deliverable Details">
                        Deliverable Details
                    </h1>

                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: nowrap; flex-shrink: 0;">
                        <span id="campaignModalIdBadge" style="font-size: 11px; font-family: monospace; font-weight: 800; background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); color: var(--color-text-secondary); padding: 2px 7px; border-radius: 6px; white-space: nowrap;">
                            #...
                        </span>
                        <span id="campaignModalPostTypeBadge" style="font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #3b82f6; background: rgba(59,130,246,0.1); border: 1px solid rgba(59,130,246,0.25); padding: 2px 8px; border-radius: 6px; white-space: nowrap;">
                            Outlines
                        </span>
                        <span id="campaignModalStatusBadge" style="font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: var(--color-text-secondary); background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); padding: 2px 8px; border-radius: 6px; white-space: nowrap;">
                            To Do
                        </span>
                        <span id="campaignModalPriorityBadge" style="font-size: 10px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #10b981; background: rgba(16,185,129,0.1); border: 1px solid rgba(16,185,129,0.25); padding: 2px 8px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; white-space: nowrap;">
                            <span id="campaignModalPriorityDot" style="width: 5px; height: 5px; border-radius: 50%; background: #10b981;"></span>
                            <span id="campaignModalPriorityText">Medium</span>
                        </span>
                    </div>
                </div>

                {{-- Right: Esc & Close buttons --}}
                <div style="display: flex; align-items: center; gap: 8px; flex-shrink: 0;">
                    <button type="button" 
                            onclick="closeCampaignDetailsModal()" 
                            style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); color: var(--color-text-secondary); font-size: 11px; font-weight: 700; padding: 5px 10px; border-radius: 8px; cursor: pointer; transition: all 0.15s; display: inline-flex; align-items: center; gap: 4px;"
                            onmouseover="this.style.color='var(--color-text-primary)'; this.style.borderColor='var(--color-text-primary)';"
                            onmouseout="this.style.color='var(--color-text-secondary)'; this.style.borderColor='var(--color-border-primary)';"
                            title="Close full page (Esc)">
                        <span>Esc</span>
                    </button>
                    <button type="button" 
                            onclick="closeCampaignDetailsModal()" 
                            style="background: transparent; border: 1px solid var(--color-border-primary); cursor: pointer; color: var(--color-text-secondary); width: 30px; height: 30px; border-radius: 8px; display: flex; align-items: center; justify-content: center; transition: all 0.15s;"
                            onmouseover="this.style.color='var(--color-text-primary)'; this.style.borderColor='var(--color-text-primary)';"
                            onmouseout="this.style.color='var(--color-text-secondary)'; this.style.borderColor='var(--color-border-primary)';"
                            title="Close (Esc)">
                        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>
            </div>
        </div>

        {{-- Full Page Scrollable Content Body (Two-Column Split Layout) --}}
        <div style="overflow-y: auto; flex: 1; width: 100%;">
            <div id="campaignModalBody" style="max-width: 1400px; margin: 0 auto; width: 100%; padding: 24px 28px 48px 28px;">
                {{-- Content injected by renderCampaignDetailsModalContent() --}}
            </div>
        </div>

        {{-- Full Page Bottom Bar (Clean metadata without redundant navigation) --}}
        <div style="padding: 12px 28px; background: var(--color-bg-secondary); border-top: 1px solid var(--color-border-primary); flex-shrink: 0;">
            <div style="max-width: 1400px; margin: 0 auto; display: flex; align-items: center; justify-content: space-between; gap: 16px;">
                <div id="campaignModalFooterMeta" style="font-size: 11.5px; color: var(--color-text-secondary);">
                    {{-- ID / Created date --}}
                </div>
                <div style="font-size: 11px; color: var(--color-text-secondary); opacity: 0.7;">
                    Press <kbd style="background: var(--color-bg-primary); border: 1px solid var(--color-border-primary); padding: 1px 5px; border-radius: 4px; font-size: 10px;">Esc</kbd> to return to Kanban
                </div>
            </div>
        </div>
    </div>
</div>
