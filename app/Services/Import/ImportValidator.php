<?php

namespace App\Services\Import;

use App\Enums\Priority;
use App\Enums\ProjectStatus;
use App\Enums\TaskStatus;
use App\Models\Comment;
use App\Models\Department;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use App\Models\Organization;
use App\Models\OrgMember;
use App\Models\Project;
use App\Models\Role;
use App\Models\Task;
use App\Models\User;
use App\Rules\ValidPhoneNumber;
use App\Support\CompanyRoleRules;
use App\Support\DateRange;
use App\Support\TaskDueDateExtension;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rules\Password;

/**
 * Runs validation EXACTLY ONCE, at upload time, writing one ImportRow per
 * sheet row into import_rows — the review grid (Part 4) and commit
 * (Part 5) both read from there, never re-parsing or re-validating.
 *
 * Sheets are processed in strict dependency order (Companies ->
 * Departments -> Users -> Company Roles -> cross-validate -> Projects ->
 * Tasks -> Subtasks/Task Documents/Task Comments), threading one
 * ImportValidationContext through the whole pass so a later sheet can
 * check whether something an earlier sheet referenced was valid, and a
 * failed row automatically blocks anything that depended on it
 * (cascading invalidation) instead of failing independently.
 */
class ImportValidator
{
    /** SOL-0026: a Subtasks/Task Documents/Task Comments row its task already has. */
    public const ALREADY_ON_TASK = 'Already on this task: will be skipped.';

    /** Config-driven (config/import.php) rather than a fixed constant, so the limit can be tuned per environment without a code deploy. */
    public static function maxTotalRows(): int
    {
        return config('import.max_total_rows');
    }

    public function __construct(
        private readonly ImportSpreadsheetParser $parser,
        private readonly EmployeeIdGenerator $employeeIdGenerator,
        private readonly DuplicateDetector $duplicateDetector,
    ) {}

    /**
     * @return array<string, int> total row count per sheet — used by the
     *                            controller to enforce MAX_TOTAL_ROWS
     *                            before a batch is even created.
     */
    public function countRows(string $filePath): array
    {
        $sheets = $this->parser->parse($filePath);

        return collect($sheets)->map(fn ($rows) => count($rows))->all();
    }

    public function validate(ImportBatch $batch, string $filePath): void
    {
        $sheets = $this->parser->parse($filePath);
        $context = new ImportValidationContext;

        DB::transaction(function () use ($batch, $sheets, $context) {
            $this->insertRows($batch, 'Companies', $this->validateCompanies($sheets['Companies'], $context), $context);
            $this->insertRows($batch, 'Departments', $this->validateDepartments($sheets['Departments'], $context), $context);
            $this->insertRows($batch, 'Users', $this->validateUsers($sheets['Users'], $context), $context);
            $this->insertRows($batch, 'Company Roles', $this->validateCompanyRoles($sheets['Company Roles'], $context), $context);
            $this->crossValidateUserTypeAgainstRoles($context);
            $this->insertRows($batch, 'Projects', $this->validateProjects($sheets['Projects'], $context), $context);
            $this->insertRows($batch, 'Tasks', $this->validateTasks($sheets['Tasks'], $context), $context);
            $this->insertRows($batch, 'Subtasks', $this->validateSubtasks($sheets['Subtasks'], $context), $context);
            $this->markExtendedTasksAsUpdates($batch, $context);
            $this->insertRows($batch, 'Task Documents', $this->validateTaskDocuments($sheets['Task Documents'], $context), $context);
            $this->insertRows($batch, 'Task Comments', $this->validateTaskComments($sheets['Task Comments'], $context), $context);
        });
    }

    // -- Companies --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateCompanies(array $rows, ImportValidationContext $context): array
    {
        $result = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $name = $cells['name'];
            $idCode = $cells['id'];

            if (empty($name)) {
                $result[] = $this->errorRow('Companies', $row, 'Company Name is required.');

                continue;
            }

            if ($this->exceedsMaxLength($name)) {
                $result[] = $this->errorRow('Companies', $row, 'Company Name must be 255 characters or fewer.');

                continue;
            }

            if ($idCode === null) {
                $context->validCompanyNames[$context->companyKey($name)] = true;
                $result[] = $this->row('Companies', $row, 'insert', 'valid');

                continue;
            }

            $organizationId = ImportIdCodec::decode(ImportIdCodec::COMPANY_PREFIX, $idCode);
            $organization = $organizationId !== null ? Organization::find($organizationId) : null;
            if ($organization === null) {
                $context->blockedCompanyNames[$context->companyKey($name)] = true;
                $result[] = $this->errorRow('Companies', $row, "ID \"{$idCode}\" does not match any existing company.");

                continue;
            }

            $context->validCompanyNames[$context->companyKey($name)] = true;
            $action = $organization->name === $name ? 'no_change' : 'update';
            $result[] = $this->row('Companies', $row, $action, 'valid');
        }

        return $result;
    }

    // -- Departments --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateDepartments(array $rows, ImportValidationContext $context): array
    {
        $result = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $name = $cells['name'];
            $companyName = $cells['company'];
            $idCode = $cells['id'];

            if (empty($name)) {
                $result[] = $this->errorRow('Departments', $row, 'Department Name is required.');

                continue;
            }

            if ($this->exceedsMaxLength($name)) {
                $result[] = $this->errorRow('Departments', $row, 'Department Name must be 255 characters or fewer.');

                continue;
            }

            if (empty($companyName)) {
                $result[] = $this->errorRow('Departments', $row, 'Company is required.');

                continue;
            }

            $companyState = $this->companyState($companyName, $context);
            if ($companyState === 'blocked') {
                $result[] = $this->errorRow('Departments', $row, "Blocked: referenced Company \"{$companyName}\" failed validation.");

                continue;
            }

            if ($companyState === 'missing') {
                $result[] = $this->errorRow('Departments', $row, "Company \"{$companyName}\" does not exist.");

                continue;
            }

            $deptKey = $context->departmentKey($companyName, $name);

            if ($idCode === null) {
                if (isset($context->validDepartmentKeys[$deptKey])) {
                    $result[] = $this->errorRow('Departments', $row, "Duplicate: \"{$name}\" is already being added for \"{$companyName}\" earlier in this file.");

                    continue;
                }

                $context->validDepartmentKeys[$deptKey] = true;
                $result[] = $this->row('Departments', $row, 'insert', 'valid');

                continue;
            }

            $departmentId = ImportIdCodec::decode(ImportIdCodec::DEPARTMENT_PREFIX, $idCode);
            $department = $departmentId !== null ? Department::withoutGlobalScopes()->find($departmentId) : null;
            if ($department === null) {
                $context->blockedDepartmentKeys[$deptKey] = true;
                $result[] = $this->errorRow('Departments', $row, "ID \"{$idCode}\" does not match any existing department.");

                continue;
            }

            $context->validDepartmentKeys[$deptKey] = true;
            $targetOrganizationId = Organization::where('name', $companyName)->value('id');
            $action = ($department->name === $name && $department->organization_id === $targetOrganizationId) ? 'no_change' : 'update';
            $result[] = $this->row('Departments', $row, $action, 'valid');
        }

        return $result;
    }

    // -- Users --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateUsers(array $rows, ImportValidationContext $context): array
    {
        $result = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $username = $cells['username'];
            $name = $cells['name'];
            $type = $cells['type'];
            $email = $cells['email'];
            $phone = $cells['phone'];

            $missing = collect(['username' => $username, 'name' => $name, 'type' => $type, 'email' => $email, 'phone' => $phone])
                ->filter(fn ($value) => empty($value))
                ->keys();

            if ($missing->isNotEmpty()) {
                $result[] = $this->errorRow('Users', $row, 'Missing required field(s): '.$missing->implode(', ').'.');

                continue;
            }

            $normalizedType = ucfirst(strtolower(trim($type)));
            if (! in_array($normalizedType, ['Employee', 'Client'], true)) {
                $result[] = $this->errorRow('Users', $row, 'Type must be Employee or Client.');

                continue;
            }

            if ($this->exceedsMaxLength($username) || $this->exceedsMaxLength($name)) {
                $result[] = $this->errorRow('Users', $row, 'Username and Name must be 255 characters or fewer.');

                continue;
            }

            if (! $this->isValidEmailFormat($email)) {
                $result[] = $this->errorRow('Users', $row, 'Please enter a valid email address.');

                continue;
            }

            $existingByUsername = User::where('username', $username)->first();
            $existingByEmail = User::where('email', $email)->first();

            if ($existingByUsername && $existingByEmail && $existingByUsername->id !== $existingByEmail->id) {
                $result[] = $this->errorRow('Users', $row, "Ambiguous: Username \"{$username}\" and Email \"{$email}\" match two different existing users.");

                continue;
            }

            $existing = $existingByUsername ?? $existingByEmail;

            $emailKey = $context->normalize($email);
            if (isset($context->emailsSeenThisFile[$emailKey]) && $context->emailsSeenThisFile[$emailKey] !== $username) {
                $result[] = $this->errorRow('Users', $row, "Duplicate: Email \"{$email}\" is already used by another row in this file.");

                continue;
            }

            $phoneError = null;
            (new ValidPhoneNumber)->validate('phone', $phone, function (string $message) use (&$phoneError) {
                $phoneError = $message;
            });
            if ($phoneError !== null) {
                $result[] = $this->errorRow('Users', $row, $phoneError);

                continue;
            }

            $password = $cells['password'];
            if (! empty($password)) {
                $passwordValidator = ValidatorFacade::make(['password' => $password], [
                    'password' => ['string', Password::min(8)->mixedCase()->numbers()->symbols()],
                ]);
                if ($passwordValidator->fails()) {
                    $result[] = $this->errorRow('Users', $row, $passwordValidator->errors()->first('password'));

                    continue;
                }
            }

            $employeeId = $cells['employee_id'];
            if (! empty($employeeId)) {
                if ($this->exceedsMaxLength($employeeId)) {
                    $result[] = $this->errorRow('Users', $row, 'Employee ID must be 255 characters or fewer.');

                    continue;
                }

                $employeeIdTaken = User::where('employee_id', $employeeId)
                    ->when($existing, fn ($query) => $query->whereKeyNot($existing->id))
                    ->exists();
                if ($employeeIdTaken) {
                    $result[] = $this->errorRow('Users', $row, "Employee ID \"{$employeeId}\" is already in use.");

                    continue;
                }
            } elseif (! $existing) {
                // Preview-only, written into raw_data for the review
                // grid's benefit — discarded at commit time in favor of a
                // freshly-generated id (time may have passed and other
                // users may have been created between upload and commit).
                $prefix = $this->employeeIdGenerator->prefixFor(strtolower($normalizedType));
                $previewedEmployeeId = $this->employeeIdGenerator->next(strtolower($normalizedType), $context->employeeIdClaimed);
                $context->employeeIdClaimed[$prefix] = ImportIdCodec::decode($prefix, $previewedEmployeeId);
                $row['cells']['employee_id'] = $previewedEmployeeId;
            }

            $context->emailsSeenThisFile[$emailKey] = $username;

            $duplicateWarning = null;
            if (! $existing) {
                $candidates = User::query()
                    ->where(function ($query) use ($username, $email) {
                        $query->where('username', '!=', $username)->where('email', '!=', $email);
                    })
                    ->limit(200)
                    ->get(['name', 'email'])
                    ->map(fn (User $user) => ['name' => $user->name, 'email' => $user->email])
                    ->all();

                $duplicateWarning = $this->duplicateDetector->findSimilarUser($name, $email, $candidates);
            }

            $action = $existing ? 'update' : 'insert';
            $status = $duplicateWarning ? 'warning' : 'valid';

            $entry = $this->row('Users', $row, $action, $status, $duplicateWarning);
            $entry['__username'] = $username;
            $result[] = $entry;

            $context->usersSeen[$username] = [
                'type' => $normalizedType,
                'valid' => true,
                // filled in by insertRows(), once the row actually exists
                'importRowId' => null,
            ];
        }

        return $result;
    }

    // -- Company Roles --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateCompanyRoles(array $rows, ImportValidationContext $context): array
    {
        $result = [];
        $assignableSlugsByName = Role::assignableInCompany()->get()->keyBy(fn (Role $role) => strtolower($role->name));

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $username = $cells['username'];
            $companyName = $cells['company'];
            $roleName = $cells['role'];

            if (empty($username) || empty($companyName) || empty($roleName)) {
                $result[] = $this->errorRow('Company Roles', $row, 'Username, Company, and Role are all required.');

                continue;
            }

            $userInfo = $this->resolveUsername($username, $context);
            if (! $userInfo['exists']) {
                $result[] = $this->errorRow('Company Roles', $row, "Username \"{$username}\" does not exist and isn't on the Users tab in this file.");

                continue;
            }
            if (! $userInfo['valid']) {
                $result[] = $this->errorRow('Company Roles', $row, "Blocked: Username \"{$username}\" failed validation on the Users tab.");

                continue;
            }

            $companyKey = $context->companyKey($companyName);
            $companyState = $this->companyState($companyName, $context);
            if ($companyState === 'blocked') {
                $result[] = $this->errorRow('Company Roles', $row, "Blocked: referenced Company \"{$companyName}\" failed validation.");

                continue;
            }
            if ($companyState === 'missing') {
                $result[] = $this->errorRow('Company Roles', $row, "Company \"{$companyName}\" does not exist.");

                continue;
            }

            $role = $assignableSlugsByName->get(strtolower(trim($roleName)));
            if (! $role) {
                $result[] = $this->errorRow('Company Roles', $row, 'Role must be one of: '.$assignableSlugsByName->keys()->map(fn ($n) => ucfirst($n))->implode(', ').'.');

                continue;
            }

            $fileKey = $context->companyRoleFileKey($username, $companyName);
            if (isset($context->companyRoleFileKeys[$fileKey])) {
                $result[] = $this->errorRow('Company Roles', $row, "Duplicate: \"{$username}\" already has a row for \"{$companyName}\" earlier in this file.");

                continue;
            }
            $context->companyRoleFileKeys[$fileKey] = true;

            $context->companyRolesByUsername[$username] ??= $this->existingRolesFor($username, $context);
            $context->companyRolesByUsername[$username][$companyKey] = $role->slug;

            $result[] = $this->row('Company Roles', $row, 'sync', 'valid');
        }

        return $result;
    }

    /**
     * Seeds a username's role map with whatever they already hold in the
     * database (for an existing user), keyed by normalized company name —
     * so the Client-exclusivity check below sees the FULL post-import
     * picture (existing untouched roles + this file's rows), not just the
     * rows this file happens to mention for them.
     *
     * @return array<string, string> normalized company name => role slug
     */
    private function existingRolesFor(string $username, ImportValidationContext $context): array
    {
        if (isset($context->existingRolesCache[$username])) {
            return $context->existingRolesCache[$username];
        }

        $user = User::where('username', $username)->first();
        if (! $user) {
            return $context->existingRolesCache[$username] = [];
        }

        return $context->existingRolesCache[$username] = OrgMember::where('user_id', $user->id)
            ->with(['organization:id,name', 'role:id,slug'])
            ->get()
            ->filter(fn (OrgMember $member) => $member->organization && $member->role)
            ->mapWithKeys(fn (OrgMember $member) => [$context->companyKey($member->organization->name) => $member->role->slug])
            ->all();
    }

    /**
     * Runs after both Users and Company Roles are parsed: every
     * file-provided user needs >=1 Company Roles row, and their Type must
     * be internally consistent with the FULL merged role set built above
     * (Client Type <-> only Role=Client; Employee Type <-> only
     * Staff/Management) — reusing the exact same rule CompanyRoleRules
     * already enforces on the in-app User form.
     */
    private function crossValidateUserTypeAgainstRoles(ImportValidationContext $context): void
    {
        foreach ($context->usersSeen as $username => $info) {
            if (! $info['valid'] || $info['importRowId'] === null) {
                continue;
            }

            $roles = $context->companyRolesByUsername[$username] ?? [];

            if (empty($roles)) {
                $this->markUserRowInvalid($info['importRowId'], $context, $username, 'This user has no Company Roles row — every user needs at least one.');

                continue;
            }

            $ruleError = CompanyRoleRules::validateRoleCombination($roles, grantingSuperAdmin: false);
            if ($ruleError !== null) {
                $this->markUserRowInvalid($info['importRowId'], $context, $username, $ruleError);

                continue;
            }

            $hasClientRole = in_array(Role::CLIENT, $roles, true);
            $expectedType = $hasClientRole ? 'Client' : 'Employee';
            if ($info['type'] !== $expectedType) {
                $this->markUserRowInvalid(
                    $info['importRowId'],
                    $context,
                    $username,
                    "Type is \"{$info['type']}\" but the Company Roles tab assigns them a {$expectedType}-only role set."
                );
            }
        }
    }

    private function markUserRowInvalid(int $importRowId, ImportValidationContext $context, string $username, string $message): void
    {
        ImportRow::whereKey($importRowId)->update([
            'resolved_action' => 'blocked',
            'validation_status' => 'error',
            'validation_message' => $message,
        ]);

        $context->usersSeen[$username]['valid'] = false;
    }

    // -- Projects --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateProjects(array $rows, ImportValidationContext $context): array
    {
        $result = [];

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $name = $cells['name'];
            $description = $cells['description'];
            $companyName = $cells['company'];
            $idCode = $cells['id'];

            if (empty($name) || empty($description)) {
                $result[] = $this->errorRow('Projects', $row, 'Project Name and Description are required.');

                continue;
            }

            if ($this->exceedsMaxLength($name)) {
                $result[] = $this->errorRow('Projects', $row, 'Project Name must be 255 characters or fewer.');

                continue;
            }

            if (empty($companyName)) {
                $result[] = $this->errorRow('Projects', $row, 'Company is required.');

                continue;
            }

            $companyKey = $context->companyKey($companyName);
            $companyState = $this->companyState($companyName, $context);
            if ($companyState === 'blocked') {
                $result[] = $this->errorRow('Projects', $row, "Blocked: referenced Company \"{$companyName}\" failed validation.");

                continue;
            }
            if ($companyState === 'missing') {
                $result[] = $this->errorRow('Projects', $row, "Company \"{$companyName}\" does not exist.");

                continue;
            }

            if ($cells['status'] && ! $this->matchesLabel($cells['status'], ProjectStatus::cases())) {
                $result[] = $this->errorRow('Projects', $row, 'Status must be one of: '.collect(ProjectStatus::cases())->map->label()->implode(', ').'.');

                continue;
            }

            if ($cells['priority'] && ! $this->matchesLabel($cells['priority'], Priority::cases())) {
                $result[] = $this->errorRow('Projects', $row, 'Priority must be one of: '.collect(Priority::cases())->map->label()->implode(', ').'.');

                continue;
            }

            $clientUsername = $cells['client_username'];
            if (! empty($clientUsername)) {
                $userInfo = $this->resolveUsername($clientUsername, $context);
                if (! $userInfo['exists'] || ! $userInfo['valid']) {
                    $result[] = $this->errorRow('Projects', $row, "Client Username \"{$clientUsername}\" is not a valid user in this file or the database.");

                    continue;
                }

                $clientRole = $context->companyRolesByUsername[$clientUsername][$companyKey]
                    ?? $this->existingRolesFor($clientUsername, $context)[$companyKey]
                    ?? null;

                if ($clientRole !== Role::CLIENT) {
                    $result[] = $this->errorRow('Projects', $row, "Client Username \"{$clientUsername}\" does not hold the Client role for \"{$companyName}\".");

                    continue;
                }
            }

            $staffError = null;
            $staffUsernames = collect(explode(',', $cells['staff_usernames'] ?? ''))
                ->map(fn ($u) => trim($u))
                ->filter();

            foreach ($staffUsernames as $staffUsername) {
                $userInfo = $this->resolveUsername($staffUsername, $context);
                if (! $userInfo['exists'] || ! $userInfo['valid']) {
                    $staffError = "Assigned Staff \"{$staffUsername}\" is not a valid user in this file or the database.";
                    break;
                }

                $belongsToCompany = array_key_exists($companyKey, $context->companyRolesByUsername[$staffUsername] ?? $this->existingRolesFor($staffUsername, $context));
                if (! $belongsToCompany) {
                    $staffError = "Assigned Staff \"{$staffUsername}\" does not belong to \"{$companyName}\".";
                    break;
                }
            }

            if ($staffError !== null) {
                $result[] = $this->errorRow('Projects', $row, $staffError);

                continue;
            }

            $projectKey = $context->projectKey($companyName, $name);

            if ($idCode === null) {
                $context->validProjectKeys[$projectKey] = true;
                $result[] = $this->row('Projects', $row, 'insert', 'valid');

                continue;
            }

            $projectId = ImportIdCodec::decode(ImportIdCodec::PROJECT_PREFIX, $idCode);
            $project = $projectId !== null ? Project::withoutGlobalScopes()->find($projectId) : null;
            if ($project === null) {
                $context->blockedProjectKeys[$projectKey] = true;
                $result[] = $this->errorRow('Projects', $row, "ID \"{$idCode}\" does not match any existing project.");

                continue;
            }

            $context->validProjectKeys[$projectKey] = true;
            $action = $this->projectUnchanged($project, $name, $description, $companyName, $clientUsername, $cells, $staffUsernames) ? 'no_change' : 'update';
            $result[] = $this->row('Projects', $row, $action, 'valid');
        }

        return $result;
    }

    /**
     * @param  array<string, ?string>  $cells
     * @param  Collection<int, string>  $staffUsernames
     */
    private function projectUnchanged(Project $project, string $name, string $description, string $companyName, ?string $clientUsername, array $cells, Collection $staffUsernames): bool
    {
        $targetOrganizationId = Organization::where('name', $companyName)->value('id');
        $targetStatus = $cells['status'] ? ImportFieldResolver::resolveEnumValue(ProjectStatus::cases(), $cells['status']) : ProjectStatus::Open->value;
        $targetPriority = $cells['priority'] ? ImportFieldResolver::resolveEnumValue(Priority::cases(), $cells['priority']) : Priority::Medium->value;

        $currentClientUsername = $project->primaryClient()?->username;
        $clientUnchanged = $this->normalizeUsername($currentClientUsername) === $this->normalizeUsername($clientUsername);

        $currentStaffUsernames = $project->staff()->pluck('username')->map(fn ($u) => strtolower(trim($u)))->sort()->values()->all();
        $targetStaffUsernames = $staffUsernames->map(fn ($u) => strtolower(trim($u)))->sort()->values()->all();

        return $project->organization_id === $targetOrganizationId
            && $project->name === $name
            && $project->description === $description
            && $project->status->value === $targetStatus
            && $project->priority->value === $targetPriority
            && $clientUnchanged
            && $currentStaffUsernames === $targetStaffUsernames;
    }

    private function normalizeUsername(?string $username): string
    {
        return strtolower(trim((string) $username));
    }

    // -- Tasks --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateTasks(array $rows, ImportValidationContext $context): array
    {
        $result = [];
        $existingTasksByProject = $this->prefetchExistingTasksByProject($rows, $context);

        foreach ($rows as $row) {
            $cells = $row['cells'];
            $taskRef = $cells['task_ref'];
            $projectName = $cells['project_name'];
            $companyName = $cells['company'];
            $departmentName = $cells['department'];
            $title = $cells['title'];

            if (empty($taskRef) || ! ctype_digit((string) $taskRef)) {
                $result[] = $this->errorRow('Tasks', $row, 'Task Ref is required and must be a plain number.');

                continue;
            }
            $taskRefNumber = (int) $taskRef;

            if (isset($context->taskRefs[$taskRefNumber])) {
                $result[] = $this->errorRow('Tasks', $row, "Duplicate: Task Ref {$taskRefNumber} is already used earlier in this file.");

                continue;
            }

            if (empty($title) || empty($projectName) || empty($companyName) || empty($departmentName)) {
                $result[] = $this->errorRow('Tasks', $row, 'Title, Project Name, Company, and Department are all required.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            if ($this->exceedsMaxLength($title)) {
                $result[] = $this->errorRow('Tasks', $row, 'Title must be 255 characters or fewer.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            // SOL-0026: two rows with the same Project and Title would be
            // one task at commit (matched by title), the second overwriting
            // the first and taking its subtasks, documents and comments.
            // Ignoring case and surrounding spaces, as the commit does. The
            // first row stays; every later one is an error, and its own
            // Subtasks/Documents/Comments rows show as blocked.
            $titleKey = $context->projectKey($companyName, $projectName).'|'.$context->normalize($title);
            if ($first = $context->taskTitleKeysSeen[$titleKey] ?? null) {
                $result[] = $this->errorRow('Tasks', $row, "Duplicate: Row {$first['rowNumber']} (Task Ref {$first['taskRef']}) already has this Project and Title in this file. Give each task a unique title, or merge the rows.");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }
            $context->taskTitleKeysSeen[$titleKey] = ['taskRef' => $taskRefNumber, 'rowNumber' => $row['row_number']];

            $companyKey = $context->companyKey($companyName);
            $companyState = $this->companyState($companyName, $context);
            if ($companyState === 'blocked') {
                $result[] = $this->errorRow('Tasks', $row, "Blocked: referenced Company \"{$companyName}\" failed validation.");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }
            if ($companyState === 'missing') {
                $result[] = $this->errorRow('Tasks', $row, "Company \"{$companyName}\" does not exist.");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            $deptState = $this->departmentState($companyName, $departmentName, $context);
            if ($deptState === 'blocked') {
                $result[] = $this->errorRow('Tasks', $row, "Blocked: referenced Department \"{$departmentName}\" failed validation.");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }
            if ($deptState === 'missing') {
                $result[] = $this->errorRow('Tasks', $row, "Department \"{$departmentName}\" does not belong to \"{$companyName}\".");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            $projectState = $this->projectState($companyName, $projectName, $context);
            if ($projectState === 'blocked') {
                $result[] = $this->errorRow('Tasks', $row, "Blocked: referenced Project \"{$projectName}\" failed validation.");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }
            if ($projectState === 'missing') {
                $result[] = $this->errorRow('Tasks', $row, "Project \"{$projectName}\" does not exist for \"{$companyName}\".");
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            if (! $this->matchesLabel($cells['priority'] ?? '', Priority::cases())) {
                $result[] = $this->errorRow('Tasks', $row, 'Priority must be one of: '.collect(Priority::cases())->map->label()->implode(', ').'.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            if (! $this->matchesLabel($cells['status'] ?? '', TaskStatus::cases())) {
                $result[] = $this->errorRow('Tasks', $row, 'Status must be one of: '.collect(TaskStatus::cases())->map->label()->implode(', ').'.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            if (! empty($cells['start_date']) && ! $this->isValidDateFormat($cells['start_date'])) {
                $result[] = $this->errorRow('Tasks', $row, 'Start Date must be a valid date in DD/MM/YYYY format.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            if (! empty($cells['due_date']) && ! $this->isValidDateFormat($cells['due_date'])) {
                $result[] = $this->errorRow('Tasks', $row, 'Due Date must be a valid date in DD/MM/YYYY format.');
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            // SOL-0022: same rule as the task form, including its exception:
            // a row repeating an existing task's own stored dates isn't
            // checked, so a task started late (start after due, see
            // TaskObserver::saving()) can still be re-imported, e.g. to
            // change its assignee.
            $taskStartDate = ImportFieldResolver::parseDate($cells['start_date'] ?? null);
            $taskDueDate = ImportFieldResolver::parseDate($cells['due_date'] ?? null);
            $matchingTask = $this->findExistingTask($existingTasksByProject[$context->projectKey($companyName, $projectName)] ?? collect(), $title);
            $storedDates = $matchingTask
                && DateRange::normalize($matchingTask->start_date) === $taskStartDate
                && DateRange::normalize($matchingTask->due_date) === $taskDueDate;
            if (! $storedDates && DateRange::dueBeforeStart($taskStartDate, $taskDueDate)) {
                $result[] = $this->errorRow('Tasks', $row, DateRange::DUE_BEFORE_START);
                $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                continue;
            }

            // The start date this task will actually have, which a subtask
            // with a blank start copies. A blank start on a task moving
            // into In Progress becomes today when it's saved
            // (TaskObserver::saving()); an existing task already In
            // Progress isn't moving into it, so it stays blank.
            $subtaskStartDefault = $taskStartDate;
            $movesIntoInProgress = ImportFieldResolver::resolveEnumValue(TaskStatus::cases(), $cells['status']) === TaskStatus::InProgress->value
                && $matchingTask?->status !== TaskStatus::InProgress;
            if ($subtaskStartDefault === null && $movesIntoInProgress) {
                $subtaskStartDefault = now()->toDateString();
            }

            $assigneeUsername = $cells['assignee_username'];
            if (! empty($assigneeUsername)) {
                $userInfo = $this->resolveUsername($assigneeUsername, $context);
                if (! $userInfo['exists'] || ! $userInfo['valid']) {
                    $result[] = $this->errorRow('Tasks', $row, "Assignee \"{$assigneeUsername}\" is not a valid user in this file or the database.");
                    $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                    continue;
                }

                $belongsToCompany = array_key_exists($companyKey, $context->companyRolesByUsername[$assigneeUsername] ?? $this->existingRolesFor($assigneeUsername, $context));
                if (! $belongsToCompany) {
                    $result[] = $this->errorRow('Tasks', $row, "Assignee \"{$assigneeUsername}\" does not belong to \"{$companyName}\".");
                    $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: true);

                    continue;
                }
            }

            $existingTasks = $existingTasksByProject[$context->projectKey($companyName, $projectName)] ?? collect();
            $existingTitles = $existingTasks->pluck('title')->all();

            $duplicateWarning = null;
            $extensionWarning = null;
            $existingTask = null;
            $action = 'insert';

            // SOL-0026: matched ignoring case and surrounding spaces, the
            // same as the commit (ImportCommitService::commitTasks()), so the
            // review page and the commit agree on which task a row updates.
            if ($existingTask = $this->findExistingTask($existingTasks, $title)) {
                $action = $this->taskUnchanged($existingTask, $departmentName, $assigneeUsername, $cells) ? 'no_change' : 'update';

                // SOL-0022: a task is never due before its own subtasks.
                // Nobody is there to confirm moving the date during an
                // import, so the commit extends it (ImportCommitService)
                // and the review page says so before Import is clicked.
                $latestSubtaskDue = $taskDueDate !== null ? TaskDueDateExtension::latestSubtaskDue($existingTask) : null;
                if ($latestSubtaskDue !== null && $latestSubtaskDue > $taskDueDate) {
                    $extensionWarning = 'Existing subtasks are due after this date: the task\'s due date will move to '.DateRange::format($latestSubtaskDue).' to fit them.';
                    // The commit changes this task, whatever the row says.
                    $action = 'update';
                }
            } else {
                $duplicateWarning = $this->duplicateDetector->findSimilarTaskTitle($title, $existingTitles);
            }

            $this->recordTaskRef($context, $taskRefNumber, $title, $companyName, $projectName, blocked: false,
                startDate: $subtaskStartDefault, dueDate: $taskDueDate, existingTaskId: $existingTask?->id, rowNumber: $row['row_number']);

            $warning = collect([$duplicateWarning, $extensionWarning])->filter()->implode(' ') ?: null;
            $status = $warning ? 'warning' : 'valid';
            // SOL-0026: which existing task (by code) a plain update row
            // changes, said without making the row a warning. A row that
            // already has a warning keeps just that.
            $message = $warning
                ?? ($action === 'update' && $existingTask->code !== null ? "Updates task {$existingTask->code}." : null);
            $result[] = $this->row('Tasks', $row, $action, $status, $message);
        }

        return $result;
    }

    // -- Subtasks / Task Documents / Task Comments --------------------------------------------------------

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateSubtasks(array $rows, ImportValidationContext $context): array
    {
        $result = [];
        /** @var array<int, int> result index => Task Ref, for rows due after their task */
        $dueAfterTask = [];
        /** @var array<int, string> Task Ref => latest subtask due date in this file */
        $latestDueByTaskRef = [];
        /** @var array<int, array<string, int>> SOL-0026: Task Ref => title key => first row number */
        $titlesSeen = [];
        // SOL-0026: the subtasks the tasks being updated already have, one
        // query for all of them.
        $existing = ExistingTaskChildren::subtasks($this->existingTaskIds($context));

        foreach ($rows as $row) {
            $cells = $row['cells'];

            if (empty($cells['title'])) {
                $result[] = $this->errorRow('Subtasks', $row, 'Subtask Title is required.');

                continue;
            }

            if ($this->exceedsMaxLength($cells['title'])) {
                $result[] = $this->errorRow('Subtasks', $row, 'Subtask Title must be 255 characters or fewer.');

                continue;
            }

            if (! empty($cells['start_date']) && ! $this->isValidDateFormat($cells['start_date'])) {
                $result[] = $this->errorRow('Subtasks', $row, 'Start Date must be a valid date in DD/MM/YYYY format.');

                continue;
            }

            if (! empty($cells['due_date']) && ! $this->isValidDateFormat($cells['due_date'])) {
                $result[] = $this->errorRow('Subtasks', $row, 'Due Date must be a valid date in DD/MM/YYYY format.');

                continue;
            }

            $taskRefError = $this->checkTaskRef($cells['task_ref'] ?? null, $context, 'Subtasks', $row);
            if ($taskRefError !== null) {
                $result[] = $taskRefError;

                continue;
            }

            // SOL-0022: checked on the dates the subtask will actually get.
            // A blank date is copied from its task when it's saved
            // (ImportCommitService::commitSubtasks()); for a blank start that
            // can be today, see validateTasks().
            $subtaskTaskRef = (int) $cells['task_ref'];
            $taskInfo = $context->taskRefs[$subtaskTaskRef];

            // SOL-0026: the same subtask twice under one task in this file.
            $titleKey = ExistingTaskChildren::titleKey($cells['title']);
            if ($firstRow = $titlesSeen[$subtaskTaskRef][$titleKey] ?? null) {
                $result[] = $this->errorRow('Subtasks', $row, "Duplicate: Row {$firstRow} already has this Subtask Title under Task Ref {$subtaskTaskRef} in this file. Give each subtask a unique title, or merge the rows.");

                continue;
            }
            $titlesSeen[$subtaskTaskRef][$titleKey] = $row['row_number'];

            // SOL-0026: a subtask the task already has (a re-import) is
            // skipped, not added again. Checked before its dates and
            // assignee, which aren't applied to it, so they can't fail it,
            // and it can't move the task's due date.
            if (isset($existing[$taskInfo['existingTaskId']][$titleKey])) {
                $result[] = $this->row('Subtasks', $row, 'no_change', 'valid', self::ALREADY_ON_TASK);

                continue;
            }

            $ownStart = ImportFieldResolver::parseDate($cells['start_date'] ?? null);
            $ownDue = ImportFieldResolver::parseDate($cells['due_date'] ?? null);
            $subtaskStart = $ownStart ?? $taskInfo['startDate'];
            $subtaskDue = $ownDue ?? $taskInfo['dueDate'];
            // Exactly the task's own dates (e.g. both left blank under a
            // task started late) aren't checked, the same exception as the
            // Add row in the app (SubtaskController::store()).
            $tasksOwnDates = $subtaskStart === $taskInfo['startDate'] && $subtaskDue === $taskInfo['dueDate'];
            if (! $tasksOwnDates && DateRange::dueBeforeStart($subtaskStart, $subtaskDue)) {
                $copied = $ownStart === null || $ownDue === null ? " A blank date is copied from its task (Ref {$subtaskTaskRef})." : '';
                $result[] = $this->errorRow('Subtasks', $row, DateRange::DUE_BEFORE_START.$copied);

                continue;
            }

            $assigneeUsername = $cells['assignee_username'] ?? null;
            if (! empty($assigneeUsername)) {
                $userInfo = $this->resolveUsername($assigneeUsername, $context);
                if (! $userInfo['exists'] || ! $userInfo['valid']) {
                    $result[] = $this->errorRow('Subtasks', $row, "Assignee \"{$assigneeUsername}\" is not a valid user in this file or the database.");

                    continue;
                }

                // checkTaskRef() already confirmed task_ref is a resolvable
                // digit string, so this is safe to re-derive here — a
                // Subtask's assignee must belong to its parent Task's
                // company, same rule Tasks itself applies to its own
                // Assignee column.
                $taskRefNumber = (int) $cells['task_ref'];
                $companyName = $context->taskRefs[$taskRefNumber]['companyName'] ?? '';
                $companyKey = $context->companyKey($companyName);
                $belongsToCompany = array_key_exists($companyKey, $context->companyRolesByUsername[$assigneeUsername] ?? $this->existingRolesFor($assigneeUsername, $context));
                if (! $belongsToCompany) {
                    $result[] = $this->errorRow('Subtasks', $row, "Assignee \"{$assigneeUsername}\" does not belong to \"{$companyName}\".");

                    continue;
                }
            }

            if ($taskInfo['dueDate'] !== null && $subtaskDue !== null && $subtaskDue > $taskInfo['dueDate']) {
                $context->extendedTaskRefs[$subtaskTaskRef] = true;
                $dueAfterTask[count($result)] = $subtaskTaskRef;
                $latestDueByTaskRef[$subtaskTaskRef] = DateRange::latest([$latestDueByTaskRef[$subtaskTaskRef] ?? null, $subtaskDue]);
            }

            $result[] = $this->row('Subtasks', $row, 'insert', 'valid');
        }

        // SOL-0022: a subtask due after its task moves the task's due date
        // out on import (nobody can confirm it), to the latest subtask's,
        // counting subtasks the task already has. Said on each such row,
        // once the latest date for that task is known.
        $newDueByTaskRef = [];
        foreach ($dueAfterTask as $index => $taskRefNumber) {
            $taskInfo = $context->taskRefs[$taskRefNumber];
            // Once per task, not per row: the subtasks it already has.
            $newDueByTaskRef[$taskRefNumber] ??= DateRange::latest([
                $latestDueByTaskRef[$taskRefNumber],
                $taskInfo['existingTaskId']
                    ? TaskDueDateExtension::latestSubtaskDue(Task::withoutGlobalScopes()->find($taskInfo['existingTaskId']))
                    : null,
            ]);
            $newDue = $newDueByTaskRef[$taskRefNumber];

            $result[$index]['validation_status'] = 'warning';
            $result[$index]['validation_message'] = 'This subtask is due after its task: the task\'s due date will move from '
                .DateRange::format($taskInfo['dueDate']).' to '.DateRange::format($newDue).'.';
        }

        return $result;
    }

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateTaskDocuments(array $rows, ImportValidationContext $context): array
    {
        $result = [];
        /** @var array<int, array<string, int>> SOL-0026: Task Ref => link => first row number */
        $linksSeen = [];
        $existing = ExistingTaskChildren::documents($this->existingTaskIds($context));

        foreach ($rows as $row) {
            $cells = $row['cells'];

            if (empty($cells['name']) || empty($cells['link'])) {
                $result[] = $this->errorRow('Task Documents', $row, 'Document Name and Document Link are required.');

                continue;
            }

            if ($this->exceedsMaxLength($cells['name'])) {
                $result[] = $this->errorRow('Task Documents', $row, 'Document Name must be 255 characters or fewer.');

                continue;
            }

            if (! $this->isValidUrlFormat($cells['link'])) {
                $result[] = $this->errorRow('Task Documents', $row, 'Document Link must be a valid URL, 2048 characters or fewer.');

                continue;
            }

            $taskRefError = $this->checkTaskRef($cells['task_ref'] ?? null, $context, 'Task Documents', $row);
            if ($taskRefError !== null) {
                $result[] = $taskRefError;

                continue;
            }

            // SOL-0026: the same link twice under one task in this file, or
            // a link the task already has (a re-import: skipped).
            $taskRefNumber = (int) $cells['task_ref'];
            $linkKey = ExistingTaskChildren::linkKey($cells['link']);
            if ($firstRow = $linksSeen[$taskRefNumber][$linkKey] ?? null) {
                $result[] = $this->errorRow('Task Documents', $row, "Duplicate: Row {$firstRow} already has this Document Link under Task Ref {$taskRefNumber} in this file. Give each document a unique link, or merge the rows.");

                continue;
            }
            $linksSeen[$taskRefNumber][$linkKey] = $row['row_number'];

            if (isset($existing[$context->taskRefs[$taskRefNumber]['existingTaskId']][$linkKey])) {
                $result[] = $this->row('Task Documents', $row, 'no_change', 'valid', self::ALREADY_ON_TASK);

                continue;
            }

            $result[] = $this->row('Task Documents', $row, 'insert', 'valid');
        }

        return $result;
    }

    /**
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function validateTaskComments(array $rows, ImportValidationContext $context): array
    {
        $result = [];
        // SOL-0026: only the comments whose body this file repeats, on the
        // tasks being updated. No rule against the same comment twice in
        // one file: that can be intended.
        $existing = ExistingTaskChildren::comments(
            $this->existingTaskIds($context),
            collect($rows)->pluck('cells.body')->filter()->values()->all(),
        );

        foreach ($rows as $row) {
            $cells = $row['cells'];

            if (empty($cells['body'])) {
                $result[] = $this->errorRow('Task Comments', $row, 'Comment Body is required.');

                continue;
            }

            // task #122: the same cap as a comment posted in the app. In
            // practice a spreadsheet stops first: Excel allows 32,767
            // characters per cell, and PhpSpreadsheet cuts cells to that.
            if (mb_strlen($cells['body']) > Comment::MAX_BODY_LENGTH) {
                $result[] = $this->errorRow('Task Comments', $row, 'Comment Body is too long (more than '.number_format(Comment::MAX_BODY_LENGTH).' characters).');

                continue;
            }

            $taskRefError = $this->checkTaskRef($cells['task_ref'] ?? null, $context, 'Task Comments', $row);
            if ($taskRefError !== null) {
                $result[] = $taskRefError;

                continue;
            }

            if (isset($existing[$context->taskRefs[(int) $cells['task_ref']]['existingTaskId']][ExistingTaskChildren::bodyKey($cells['body'])])) {
                $result[] = $this->row('Task Comments', $row, 'no_change', 'valid', self::ALREADY_ON_TASK);

                continue;
            }

            $result[] = $this->row('Task Comments', $row, 'insert', 'valid');
        }

        return $result;
    }

    /**
     * @param  array{row_number: int, cells: array<string, ?string>}  $row
     * @return array<string, mixed>|null null when the Task Ref resolves cleanly
     */
    private function checkTaskRef(?string $taskRef, ImportValidationContext $context, string $sheetName, array $row): ?array
    {
        if (empty($taskRef) || ! ctype_digit($taskRef)) {
            return $this->errorRow($sheetName, $row, 'Task Ref is required and must match a number used on the Tasks tab.');
        }

        $taskRefNumber = (int) $taskRef;
        $taskInfo = $context->taskRefs[$taskRefNumber] ?? null;

        if ($taskInfo === null) {
            return $this->errorRow($sheetName, $row, "Task Ref {$taskRefNumber} does not match any row on the Tasks tab in this file.");
        }

        if ($taskInfo['blocked']) {
            // Own fields are fine at this point (checked before this call
            // in every caller) — validation_status is 'valid', not 'error',
            // so the row doesn't read as broken on the review grid. It
            // still can't commit though: resolved_action stays 'blocked',
            // and commitEligibleRows() excludes blocked rows regardless of
            // status, so this never reaches the parent-less commit crash.
            return $this->row($sheetName, $row, 'blocked', 'valid', "Data is valid, but blocked because its parent Task (Ref {$taskRefNumber}) is invalid.");
        }

        return null;
    }

    /**
     * SOL-0022: a Tasks row saved as 'no_change' whose task a subtask in
     * this file will move out (ImportCommitService::extendTaskDueDates())
     * is a change after all, so the review page says 'update'. The Tasks
     * rows are already saved when the Subtasks sheet is checked, hence
     * after the fact.
     */
    private function markExtendedTasksAsUpdates(ImportBatch $batch, ImportValidationContext $context): void
    {
        $rowNumbers = collect(array_keys($context->extendedTaskRefs))
            ->map(fn (int $taskRef) => $context->taskRefs[$taskRef]['rowNumber'] ?? null)
            ->filter()->values()->all();

        if ($rowNumbers !== []) {
            $batch->importRows()->where('sheet_name', 'Tasks')->whereIn('row_number', $rowNumbers)
                ->where('resolved_action', 'no_change')->update(['resolved_action' => 'update']);
        }
    }

    // -- shared helpers --------------------------------------------------

    /**
     * A Company/Department/Project name doesn't need to appear on this
     * file's own Companies/Departments/Projects tab to be a valid
     * reference elsewhere — most imports only list NEW or CHANGED rows,
     * so an existing record simply not mentioned in this file is still
     * perfectly valid. Checks file state first (blocked/valid), then
     * falls back to the database for anything the file didn't touch.
     *
     * @return 'blocked'|'valid'|'missing'
     */
    private function companyState(string $companyName, ImportValidationContext $context): string
    {
        $key = $context->companyKey($companyName);

        if (isset($context->blockedCompanyNames[$key])) {
            return 'blocked';
        }

        if (isset($context->validCompanyNames[$key]) || Organization::where('name', $companyName)->exists()) {
            return 'valid';
        }

        return 'missing';
    }

    /**
     * @return 'blocked'|'valid'|'missing'
     */
    private function departmentState(string $companyName, string $departmentName, ImportValidationContext $context): string
    {
        $key = $context->departmentKey($companyName, $departmentName);

        if (isset($context->blockedDepartmentKeys[$key])) {
            return 'blocked';
        }

        if (isset($context->validDepartmentKeys[$key])) {
            return 'valid';
        }

        $exists = Department::withoutGlobalScopes()
            ->whereHas('organization', fn ($query) => $query->where('name', $companyName))
            ->where('name', $departmentName)
            ->exists();

        return $exists ? 'valid' : 'missing';
    }

    /**
     * @return 'blocked'|'valid'|'missing'
     */
    private function projectState(string $companyName, string $projectName, ImportValidationContext $context): string
    {
        $key = $context->projectKey($companyName, $projectName);

        if (isset($context->blockedProjectKeys[$key])) {
            return 'blocked';
        }

        if (isset($context->validProjectKeys[$key])) {
            return 'valid';
        }

        $exists = Project::withoutGlobalScopes()
            ->whereHas('organization', fn ($query) => $query->where('name', $companyName))
            ->where('name', $projectName)
            ->exists();

        return $exists ? 'valid' : 'missing';
    }

    /**
     * @return array{exists: bool, valid: bool}
     */
    private function resolveUsername(string $username, ImportValidationContext $context): array
    {
        if (isset($context->usersSeen[$username])) {
            return ['exists' => true, 'valid' => $context->usersSeen[$username]['valid']];
        }

        $context->usernameExistsCache[$username] ??= User::where('username', $username)->exists();

        return ['exists' => $context->usernameExistsCache[$username], 'valid' => true];
    }

    /**
     * validateTasks() calls this on every branch (blocked or valid) so
     * later sheets (Subtasks/Task Documents/Task Comments) can resolve
     * this Task Ref via checkTaskRef() regardless of how this row turned
     * out.
     */
    private function recordTaskRef(ImportValidationContext $context, int $taskRefNumber, ?string $title, ?string $companyName, ?string $projectName, bool $blocked,
        ?string $startDate = null, ?string $dueDate = null, ?int $existingTaskId = null, ?int $rowNumber = null): void
    {
        $context->taskRefs[$taskRefNumber] = [
            'title' => (string) $title,
            'companyName' => (string) $companyName,
            'projectName' => (string) $projectName,
            'blocked' => $blocked,
            // SOL-0022: the dates ('Y-m-d' or null) a subtask with a blank
            // date copies from this task (the start can be today, see
            // validateTasks()), and the task it updates, if any.
            'startDate' => $startDate,
            'dueDate' => $dueDate,
            'existingTaskId' => $existingTaskId,
            'rowNumber' => $rowNumber,
        ];
    }

    /**
     * One query per distinct (Company, Project) pair referenced on the
     * Tasks tab, instead of one (or two) queries per row — a file with
     * hundreds of task rows against a handful of projects previously ran
     * hundreds of near-identical queries. Also fixes a latent scoping gap:
     * the prior per-row lookup matched a task's title against ANY project
     * with that name, not scoped to the row's own company, so two
     * companies with identically-named projects could cross-match.
     *
     * @param  array<int, array{row_number: int, cells: array<string, ?string>}>  $rows
     * @return array<string, Collection<int, Task>> normalized "company|project" => existing tasks in that project
     */
    private function prefetchExistingTasksByProject(array $rows, ImportValidationContext $context): array
    {
        $pairs = collect($rows)
            ->map(fn ($row) => ['company' => $row['cells']['company'] ?? null, 'project' => $row['cells']['project_name'] ?? null])
            ->filter(fn ($pair) => ! empty($pair['company']) && ! empty($pair['project']))
            ->unique(fn ($pair) => $context->projectKey($pair['company'], $pair['project']));

        $tasksByProject = [];
        foreach ($pairs as $pair) {
            $tasksByProject[$context->projectKey($pair['company'], $pair['project'])] = Task::withoutGlobalScopes()
                ->whereHas('project', fn ($query) => $query->where('name', $pair['project'])
                    ->whereHas('organization', fn ($orgQuery) => $orgQuery->where('name', $pair['company']))
                )
                ->with(['department:id,name', 'assignee:id,username', 'organization:id,code'])
                ->get();
        }

        return $tasksByProject;
    }

    /**
     * SOL-0026: the ids of the existing tasks this file updates (Tasks rows
     * that matched one and weren't blocked): the only tasks whose subtasks,
     * documents and comments a child row can already be on.
     *
     * @return list<int>
     */
    private function existingTaskIds(ImportValidationContext $context): array
    {
        return collect($context->taskRefs)
            ->reject(fn (array $info) => $info['blocked'])
            ->pluck('existingTaskId')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * SOL-0026: the existing task a Tasks row's title matches, ignoring case
     * and surrounding spaces, as the commit does
     * (ImportCommitService::commitTasks()). The oldest if several do.
     *
     * @param  Collection<int, Task>  $tasks
     */
    private function findExistingTask(Collection $tasks, string $title): ?Task
    {
        $key = ExistingTaskChildren::titleKey($title);

        return $tasks->sortBy('id')->first(fn (Task $task) => ExistingTaskChildren::titleKey($task->title) === $key);
    }

    private function taskUnchanged(Task $task, string $departmentName, ?string $assigneeUsername, array $cells): bool
    {
        $targetPriority = ImportFieldResolver::resolveEnumValue(Priority::cases(), $cells['priority']);
        $targetStatus = ImportFieldResolver::resolveEnumValue(TaskStatus::cases(), $cells['status']);
        $targetDueDate = ImportFieldResolver::parseDate($cells['due_date'] ?? null);
        $targetStartDate = ImportFieldResolver::parseDate($cells['start_date'] ?? null);

        // SOL-0026: a title matched ignoring case but written differently
        // renames the task at commit, so it's a change.
        return $task->title === $cells['title']
            && $task->department?->name === $departmentName
            && $this->normalizeUsername($task->assignee?->username) === $this->normalizeUsername($assigneeUsername)
            && (string) ($task->description ?? '') === (string) ($cells['description'] ?? '')
            && $task->priority->value === $targetPriority
            && $task->status->value === $targetStatus
            && $task->due_date?->format('Y-m-d') === $targetDueDate
            && $task->start_date?->format('Y-m-d') === $targetStartDate;
    }

    /**
     * @param  array<int, \BackedEnum&object{label(): string}>  $cases
     */
    private function matchesLabel(string $value, array $cases): bool
    {
        $normalized = strtolower(trim($value));

        foreach ($cases as $case) {
            if (strtolower($case->label()) === $normalized) {
                return true;
            }
        }

        return false;
    }

    /** Mirrors StoreUserRequest's email rules exactly (email:rfc,filter + the same regex) so a malformed address is caught the same way here as on the in-app Add User form. */
    private function isValidEmailFormat(string $email): bool
    {
        return ValidatorFacade::make(['email' => $email], [
            'email' => ['email:rfc,filter', 'regex:/^[^\s@]+@[^\s@]+\.[^\s@]+$/'],
        ])->passes();
    }

    /** Mirrors DocumentController's 'link' rule (string|max:2048|url). */
    private function isValidUrlFormat(string $url): bool
    {
        return ValidatorFacade::make(['url' => $url], ['url' => ['url', 'max:2048']])->passes();
    }

    private function exceedsMaxLength(string $value, int $max = 255): bool
    {
        return mb_strlen($value) > $max;
    }

    /**
     * Parses a "DD/MM/YYYY" date strictly — createFromFormat() alone can
     * silently overflow an invalid date (e.g. 31/02/2026 rolls into
     * March) instead of failing, so the round-trip is checked too.
     */
    private function isValidDateFormat(string $value): bool
    {
        try {
            $date = Carbon::createFromFormat('d/m/Y', $value);
        } catch (\Exception) {
            return false;
        }

        return $date !== false && $date->format('d/m/Y') === $value;
    }

    /**
     * @param  array{row_number: int, cells: array<string, ?string>}  $row
     * @return array<string, mixed>
     */
    private function row(string $sheetName, array $row, string $action, string $status, ?string $message = null): array
    {
        return [
            'sheet_name' => $sheetName,
            'row_number' => $row['row_number'],
            'raw_data' => $row['cells'],
            'resolved_action' => $action,
            'validation_status' => $status,
            'validation_message' => $message,
        ];
    }

    /**
     * @param  array{row_number: int, cells: array<string, ?string>}  $row
     * @return array<string, mixed>
     */
    private function errorRow(string $sheetName, array $row, string $message): array
    {
        return $this->row($sheetName, $row, 'blocked', 'error', $message);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function insertRows(ImportBatch $batch, string $sheetName, array $rows, ImportValidationContext $context): void
    {
        foreach ($rows as $entry) {
            $username = $entry['__username'] ?? null;
            unset($entry['__username']);

            $importRow = $batch->importRows()->create($entry);

            // crossValidateUserTypeAgainstRoles() needs this id to
            // retroactively mark a Users row invalid once the Company
            // Roles sheet (processed after Users) is fully known.
            if ($sheetName === 'Users' && $username !== null && isset($context->usersSeen[$username])) {
                $context->usersSeen[$username]['importRowId'] = $importRow->id;
            }
        }
    }
}
