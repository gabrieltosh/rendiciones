<?php

namespace App\Http\Controllers\Accountability;

use App\Notifications\Accountability\CreateAccountabilityNotification;
use App\Http\Requests\Accountability\AccountabilityRequest;
use App\Http\Requests\Accountability\DocumentRequest;
use App\Http\Controllers\Controller;
use App\Models\AccountabilityDetail;
use App\Models\GeneralAccounts;
use App\Models\DetailAccounts;
use App\Models\AccountAlias;
use App\Models\Accountability;
use App\Models\Management;
use Illuminate\Http\Request;
use App\Models\Employee;
use App\Models\Document;
use App\Models\Profile;
use App\Models\AccountabilityField;
use App\Models\AccountabilityLevelApproval;
use Inertia\Inertia;
use Notification;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use Redirect;
use Session;
use Auth;
use DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Config;
use App\Helpers\Hana;
use App\Models\User;
use App\Models\UserAuthorizationCycle;
use Http;
use App\Models\Audit;
use App\Services\Accountability\ExpenseDistribution;
use App\Services\Accountability\ExpenseItems;
use App\Services\Sap\DistributionRules;
use Throwable;
use Log;
class AccountabilityController extends Controller
{
    public function HandleGetReportAccountability($profile_id, $accountability_id)
    {
        $params = Management::where('group', 'company')->get();
        $company = [
            'company_name' => $params->where('name', 'company_name')->first()->value,
            'company_location' => $params->where('name', 'company_location')->first()->value,
            'nit' => $params->where('name', 'nit')->first()->value,
            'logo' => $params->where('name', 'logo')->first()->value,
        ];
        $data = Accountability::with('profile', 'user', 'detail.document')
            ->where('id', $accountability_id)
            ->first();
        $pdf = Pdf::loadView('pdf.accountability_detail', [
            'data' => $data,
            'company' => $company
        ]);
        $pdf->setPaper('letter', 'portrait');
        return $pdf->stream();
    }
    /**
     * El solicitante solo modifica sus propias rendiciones (404 si es de otro usuario) y
     * solo mientras están en borrador o rechazadas. Devuelve la redirección con el aviso
     * si la rendición ya no se puede modificar, o null si se puede.
     */
    private function HandleRejectIfLocked($profile_id, $accountability_id)
    {
        $accountability = Accountability::where('id', $accountability_id)
            ->where('user_id', Auth::id())
            ->firstOrFail();

        if ($accountability->status === null || $accountability->status === 'Rechazado') {
            return null;
        }

        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id])->with([
            'message' => "La rendición está {$accountability->status} y ya no se puede modificar.",
            'type' => 'negative',
        ]);
    }

    /** Documento que pertenece a la rendición indicada (404 si no). */
    private function HandleFindDetail($accountability_id, $document_id): AccountabilityDetail
    {
        return AccountabilityDetail::where('accountability_id', $accountability_id)->findOrFail($document_id);
    }

    public function HandleUpdateStatus($profile_id, $accountability_id, Request $request)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        $accountability = Accountability::where('id', $accountability_id)->first();
        $user = User::with('user_authorization', 'authorizationCycle.cycle.levels.levelUsers.user')
            ->where('id', $accountability->user_id)->first();

        // Una rendición sin documentos no tiene nada que autorizar
        if (!AccountabilityDetail::where('accountability_id', $accountability_id)->exists()) {
            Session::flash('message', 'Agregue al menos un documento antes de enviar la rendición a autorización.');
            Session::flash('type', 'negative');
            return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);
        }

        // Determine first level of cycle (if assigned) and notify accordingly
        $firstLevel = $this->HandleFirstCycleLevel($user->id);

        // Sin autorizador la rendición quedaría Pendiente sin que nadie la vea:
        // se mantiene en borrador, con sus documentos, hasta que se asigne uno.
        if (!$this->HandleHasAuthorizer($user, $firstLevel)) {
            Session::flash('message', "No tiene asignado un ciclo de autorización ni un autorizador. La rendición y sus documentos quedan guardados como borrador; solicite al administrador que le asigne un autorizador y vuelva a enviarla.");
            Session::flash('type', 'negative');
            return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);
        }

        // El solicitante solo envía la rendición: el estado no se toma del request
        // (si no, podría marcarse a sí mismo como Autorizado y saltar el ciclo).
        Accountability::findOrFail($accountability_id)->fill([
            'status'           => 'Pendiente',
            'current_level_id' => $firstLevel ? $firstLevel->id : null,
        ])->save();

        $params = Management::where('group', 'accountability')->get();
        if ($params->where('name', 'notification_email')->first()->value == 'SI') {
            // Un fallo del correo no debe revertir ni ocultar el envío ya guardado.
            try {
                if ($firstLevel) {
                    // Notify cycle level authorizers
                    $levelAuthorizers = User::whereIn('id', $firstLevel->levelUsers->pluck('user_id'))->get();
                    Notification::send($levelAuthorizers, new CreateAccountabilityNotification($accountability));
                } else {
                    // Legacy: notify direct authorizers
                    $authorizations = User::whereIn('id', $user->user_authorization->pluck('auth_user_id'))->get();
                    Notification::send($authorizations, new CreateAccountabilityNotification($accountability));
                }
            } catch (Throwable $e) {
                Log::warning('No se pudo notificar el envío de la rendición', [
                    'accountability_id' => $accountability_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Session::flash('message', "Rendición enviada a autorización");
        Session::flash('type', 'positive');
        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);
    }
    private function HandleFirstCycleLevel(int $user_id)
    {
        $cycleRecord = UserAuthorizationCycle::with('cycle.levels.levelUsers.user')
            ->where('user_id', $user_id)
            ->first();

        if ($cycleRecord && $cycleRecord->cycle && $cycleRecord->cycle->levels->isNotEmpty()) {
            return $cycleRecord->cycle->levels->first();
        }

        return null;
    }
    /**
     * El usuario tiene quién autorice su rendición: un ciclo cuyo primer nivel
     * tiene usuarios o, en el sistema legado, autorizadores directos.
     */
    private function HandleHasAuthorizer(User $user, $firstLevel): bool
    {
        if ($firstLevel) {
            return $firstLevel->levelUsers->isNotEmpty();
        }

        return $user->user_authorization->isNotEmpty();
    }
    public function HandleUpdateDocument(DocumentRequest $request, $profile_id, $accountability_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        $this->HandleFindDetail($accountability_id, $request->id);
        try {
            DB::transaction(function () use ($request) {
                ['code' => $acctCode, 'name' => $aliasName] = $this->HandleParseAccountKey($request->account);
                $account = DetailAccounts::where('account_code', $acctCode)->first();
                $detail = AccountabilityDetail::findOrFail($request->id);
                $detail->fill([
                    'account' => $acctCode,
                    'account_name' => $aliasName ?? ($account->alias ?? $account->account_name),
                    'date' => $request->date,
                    'document_id' => $request->document_id,
                    'document_number' => $request->document_number,
                    'authorization_number' => $request->authorization_number,
                    'cuf' => $request->cuf,
                    'control_code' => $request->control_code,
                    'business_name' => $request->business_name,
                    'nit' => $request->nit,
                    'concept' => $request->concept,
                    'amount' => $request->amount,
                    'discount' => $request->discount,
                    'excento' => $request->excento,
                    'rate' => $request->rate,
                    'gift_card' => $request->gift_card,
                    'rate_zero' => $request->rate_zero,
                    'ice' => $request->ice,
                    'project_code' => $request->project_code,
                    'distribution_rule_one' => DistributionRules::code($request->distribution_rule_one),
                    'distribution_rule_second' => DistributionRules::code($request->distribution_rule_second),
                    'distribution_rule_three' => DistributionRules::code($request->distribution_rule_three),
                    'distribution_rule_four' => DistributionRules::code($request->distribution_rule_four),
                    'distribution_rule_five' => DistributionRules::code($request->distribution_rule_five),
                ])->save();
                AccountabilityField::where('accountability_detail_id', $request->id)->delete();
                foreach ($request->field as $key => $field) {
                    AccountabilityField::create([
                        'value' => $field['value'],
                        'field_id' => $field['field_id'] ?? $field['id'],
                        'name' => $field['name'],
                        'accountability_detail_id' => $request->id
                    ]);
                }
                ExpenseDistribution::sync($detail, $request->splits, $request->lines, $request->account_splits);
                ExpenseItems::sync($detail, $request->items, (bool) Document::find($request->document_id)?->items_status);
            });
        } catch (Throwable $e) {
            // Se vuelve al formulario sin perder lo que el usuario cargó.
            Log::error('No se pudo actualizar el documento de la rendición', [
                'accountability_id' => $accountability_id,
                'error' => $e->getMessage(),
            ]);
            return Redirect::back()->withErrors([
                'general' => 'No se pudo actualizar el documento. Revise los datos e intente nuevamente; si el problema persiste, comuníquese con el administrador.',
            ]);
        }
        Session::flash('message', "Documento actualizado correctamente");
        Session::flash('type', 'positive');
        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);

    }
    public function HandleEditDocument($profile_id, $accountability_id, $document_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        Session::put('title', 'Editar gasto');
        $profile = Profile::where('id', $profile_id)->first();
        $accountability = Accountability::where('id', $accountability_id)->first();
        $accounts = $this->HandleBuildDetailAccounts($profile->id);
        $documents = Document::with('fields')->where('profile_id', $profile->id)->orderBy('name')->get();
        $data = AccountabilityDetail::with('field', 'items')
            ->where('accountability_id', $accountability_id)
            ->findOrFail($document_id);
        $data->account = $this->HandleMatchAccountKey($accounts, $data->account, $data->account_name);
        $distribution = new DistributionRules();
        $data->distribution_rule_one = $distribution->find($data->distribution_rule_one, 1);
        $data->distribution_rule_second = $distribution->find($data->distribution_rule_second, 2);
        $data->distribution_rule_three = $distribution->find($data->distribution_rule_three, 3);
        $data->distribution_rule_four = $distribution->find($data->distribution_rule_four, 4);
        $data->distribution_rule_five = $distribution->find($data->distribution_rule_five, 5);
        $split = ExpenseDistribution::forForm($data, $accounts);
        $data->unsetRelation('splits')->unsetRelation('lines');
        $data->splits = $split['splits'];
        $data->lines = $split['lines'];
        $data->account_splits = $split['account_splits'];

        return Inertia::render(
            'accountability/Detail/EditDetailNew',
            [
                'profile' => $profile,
                'accountability' => $accountability,
                'accounts' => $accounts,
                'documents' => $documents,
                'data' => $data,
                'distribution' => $distribution->all(),
                'projects' => $this->HandleGetProjects(),
            ]
        );
    }
    public function HandleDeleteDocument($profile_id, $accountability_id, $document_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        $detail = $this->HandleFindDetail($accountability_id, $document_id);
        DB::transaction(function () use ($detail) {
            // Los campos adicionales no se borran en cascada (FK sin cascade)
            AccountabilityField::where('accountability_detail_id', $detail->id)->delete();
            $detail->delete();
        });
        Session::flash('message', "Documento eliminado correctamente");
        Session::flash('type', 'positive');
        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);
    }
    public function HandleStoreDocument(DocumentRequest $request, $profile_id, $accountability_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        try {
            DB::transaction(function () use ($request, $accountability_id) {
                ['code' => $acctCode, 'name' => $aliasName] = $this->HandleParseAccountKey($request->account);
                $account = DetailAccounts::where('account_code', $acctCode)->first();
                $detail = AccountabilityDetail::create([
                    'accountability_id' => $accountability_id,
                    'account' => $acctCode,
                    'account_name' => $aliasName ?? ($account->alias ?? $account->account_name),
                    'date' => $request->date,
                    'document_id' => $request->document_id,
                    'document_number' => $request->document_number,
                    'authorization_number' => $request->authorization_number,
                    'cuf' => $request->cuf,
                    'control_code' => $request->control_code,
                    'business_name' => $request->business_name,
                    'nit' => $request->nit,
                    'concept' => $request->concept,
                    'amount' => $request->amount,
                    'discount' => $request->discount,
                    'excento' => $request->excento,
                    'rate' => $request->rate,
                    'gift_card' => $request->gift_card,
                    'rate_zero' => $request->rate_zero,
                    'ice' => $request->ice,
                    'project_code' => $request->project_code,
                    'distribution_rule_one' => DistributionRules::code($request->distribution_rule_one),
                    'distribution_rule_second' => DistributionRules::code($request->distribution_rule_second),
                    'distribution_rule_three' => DistributionRules::code($request->distribution_rule_three),
                    'distribution_rule_four' => DistributionRules::code($request->distribution_rule_four),
                    'distribution_rule_five' => DistributionRules::code($request->distribution_rule_five),
                ]);
                foreach ($request->field as $key => $field) {
                    AccountabilityField::create([
                        'value' => $field['value'],
                        'field_id' => $field['id'],
                        'name' => $field['name'],
                        'accountability_detail_id' => $detail->id
                    ]);
                }
                ExpenseDistribution::sync($detail, $request->splits, $request->lines, $request->account_splits);
                ExpenseItems::sync($detail, $request->items, (bool) Document::find($request->document_id)?->items_status);
            });
        } catch (Throwable $e) {
            // Se vuelve al formulario sin perder lo que el usuario cargó.
            Log::error('No se pudo guardar el documento de la rendición', [
                'accountability_id' => $accountability_id,
                'error' => $e->getMessage(),
            ]);
            return Redirect::back()->withErrors([
                'general' => 'No se pudo guardar el documento. Revise los datos e intente nuevamente; si el problema persiste, comuníquese con el administrador.',
            ]);
        }
        Session::flash('message', "Documento creado correctamente");
        Session::flash('type', 'positive');
        // "Guardar y agregar otro": vuelve a un formulario nuevo
        if ($request->input('then') === 'new') {
            return Redirect::route('panel.accountability.manage.detail.create', [$profile_id, $accountability_id]);
        }
        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability_id]);
    }

    public function HandleCreateDocument(Request $request, $profile_id, $accountability_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $accountability_id)) {
            return $locked;
        }
        Session::put('title', 'Nuevo gasto');
        $profile = Profile::where('id', $profile_id)->first();
        $accountability = Accountability::where('id', $accountability_id)->first();
        $accounts = $this->HandleBuildDetailAccounts($profile->id);
        $documents = Document::with('fields')->where('profile_id', $profile->id)->orderBy('name')->get();

        // "Duplicar gasto": ?from_document={id} precarga el formulario con un gasto de la misma rendición
        $template = null;
        if ($request->filled('from_document')) {
            $source = AccountabilityDetail::with('field')
                ->where('accountability_id', $accountability_id)
                ->find($request->integer('from_document'));
            if ($source) {
                $template = $this->HandleBuildDocumentTemplate($source, $accountability, $accounts, $documents);
            }
        }

        return Inertia::render(
            'accountability/Detail/CreateDetailNew',
            [
                'profile' => $profile,
                'accountability' => $accountability,
                'accounts' => $accounts,
                'documents' => $documents,
                'distribution' => (new DistributionRules())->all(),
                'projects' => $this->HandleGetProjects(),
                'template' => $template,
            ]
        );
    }

    /**
     * Datos de un gasto existente que se repiten al duplicarlo: tipo de documento, cuenta,
     * proveedor, concepto, proyecto, centros de costo y campos adicionales. No se copian
     * el número, CUF, códigos ni importes; la fecha es la de hoy si cae en el periodo.
     */
    private function HandleBuildDocumentTemplate(AccountabilityDetail $source, Accountability $accountability, $accounts, $documents): array
    {
        $today = now('America/La_Paz')->toDateString();
        $inPeriod = (!$accountability->start_date || $today >= substr((string) $accountability->start_date, 0, 10))
            && (!$accountability->end_date || $today <= substr((string) $accountability->end_date, 0, 10));

        $document = $documents->firstWhere('id', (int) $source->document_id);
        $previous = $source->field->keyBy('field_id');
        $fields = $document
            ? $document->fields->map(fn ($f) => [
                'name' => $f->name,
                'value' => optional($previous->get($f->id))->value,
                'id' => $f->id,
            ])->values()->all()
            : [];

        return [
            'document_id' => $document ? $document->id : null,
            'account' => $source->account
                ? $this->HandleMatchAccountKey($accounts, $source->account, $source->account_name)
                : null,
            'date' => $inPeriod ? $today : null,
            'business_name' => $source->business_name,
            'nit' => $source->nit,
            'concept' => $source->concept,
            'project_code' => $source->project_code,
            'distribution_rule_one' => $source->distribution_rule_one,
            'distribution_rule_second' => $source->distribution_rule_second,
            'distribution_rule_three' => $source->distribution_rule_three,
            'distribution_rule_four' => $source->distribution_rule_four,
            'distribution_rule_five' => $source->distribution_rule_five,
            'field' => $fields,
        ];
    }
    public function HandleDetailAccountability($profile_id, $accountability_id)
    {
        Session::put('title', 'Detalle de rendición');
        $profile = Profile::where('id', $profile_id)->first();
        // El solicitante solo ve sus propias rendiciones
        $accountability = Accountability::where('id', $accountability_id)
            ->where('user_id', Auth::id())
            ->firstOrFail();
        $documents = AccountabilityDetail::withCount(['lines', 'items'])
            ->where('accountability_id', $accountability_id)
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        // Enrich with global aliases
        $allCodes = collect([$accountability->account_code])
            ->merge($documents->pluck('account'))
            ->unique()->filter()->values();
        $aliasMap = AccountAlias::whereIn('acct_code', $allCodes)->pluck('alias', 'acct_code');

        $accountability->account_alias = $aliasMap[$accountability->account_code] ?? null;
        $documents = $documents->map(function ($doc) use ($aliasMap) {
            $doc->account_alias = $aliasMap[$doc->account] ?? null;
            return $doc;
        });

        $rawAudits = Audit::where('auditable_type', Accountability::class)
            ->where('auditable_id', $accountability_id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();

        // El historial del solicitante no muestra la IP de quien hizo el cambio
        $audits = $rawAudits->map(function ($audit) {
            return [
                'id' => $audit->id,
                'event' => $audit->event,
                'user' => $audit->user ? $audit->user->name : 'Sistema',
                'old_values' => $audit->old_values,
                'new_values' => $audit->new_values,
                'created_at' => \Carbon\Carbon::parse($audit->created_at)
                    ->setTimezone('America/La_Paz')
                    ->format('Y-m-d g:i A'),
            ];
        });

        $owner = User::with('user_authorization')->find($accountability->user_id);

        return Inertia::render(
            'accountability/DetailAccountabilityNew',
            [
                'profile' => $profile,
                'accountability' => $accountability,
                'documents' => $documents,
                'audits' => $audits,
                // Gastado = suma de los importes de los documentos (Recibido = accountability.total)
                'spent' => round((float) $documents->sum(fn ($doc) => (float) $doc->amount), 2),
                'rejection' => $accountability->status === 'Rechazado'
                    ? $this->HandleRejectionInfo($accountability, $rawAudits)
                    : null,
                'has_authorizer' => $owner
                    ? $this->HandleHasAuthorizer($owner, $this->HandleFirstCycleLevel($owner->id))
                    : false,
            ]
        );
    }

    /**
     * Quién rechazó la rendición y cuándo: el último rechazo registrado en el ciclo
     * de autorización o, en el sistema sin ciclo, la última auditoría que la dejó
     * Rechazada. El comentario es el de la rendición (accountabilities.comments).
     */
    private function HandleRejectionInfo(Accountability $accountability, $rawAudits): array
    {
        $candidates = collect();

        $approval = AccountabilityLevelApproval::with('user')
            ->where('accountability_id', $accountability->id)
            ->where('status', 'rechazado')
            ->orderByDesc('acted_at')
            ->orderByDesc('id')
            ->first();
        if ($approval) {
            $candidates->push([
                'by' => $approval->user?->name,
                'at' => $approval->acted_at ? \Carbon\Carbon::parse($approval->acted_at) : null,
                'comments' => $approval->comments,
            ]);
        }

        $audit = $rawAudits->first(function ($audit) {
            return $audit->event === 'updated' && data_get($audit->new_values, 'status') === 'Rechazado';
        });
        if ($audit) {
            $candidates->push([
                'by' => $audit->user?->name,
                'at' => $audit->created_at ? \Carbon\Carbon::parse($audit->created_at) : null,
                'comments' => data_get($audit->new_values, 'comments'),
            ]);
        }

        $latest = $candidates->sortByDesc(fn ($c) => $c['at']?->getTimestamp() ?? 0)->first();
        $comments = trim((string) ($accountability->comments ?? ($latest['comments'] ?? '')));

        return [
            'comments' => $comments !== '' ? $comments : null,
            'by' => $latest['by'] ?? null,
            'at' => $latest && $latest['at']
                ? $latest['at']->setTimezone('America/La_Paz')->format('Y-m-d g:i A')
                : null,
        ];
    }
    public function HandleIndexAccountability(Request $request, $profile_id)
    {
        Session::put('title', 'Rendiciones');
        $profile = Profile::where('id', $profile_id)->first();
        // detail_sum_amount = gastado (suma de los importes de los documentos)
        $accountabilities = Accountability::where('user_id', $request->user()->id)
            ->where('profile_id', $profile_id)
            ->withSum('detail', 'amount')
            ->withCount('detail')
            ->orderByDesc('id')
            ->get();
        return Inertia::render(
            'accountability/IndexAccountabilityNew',
            [
                'profile' => $profile,
                'data' => $accountabilities
            ]
        );
    }
    public function HandleGetProjects()
    {
        $params_sap = Management::where('group', 'accountability')->get();
        if ($params_sap->where('name', 'hana_enable')->first()->value == 'SI') {
            $db = Config::get('database.connections.hana.database');
            $sql =
                <<<SQL
                select
                    T1."PrjCode",
                    CONCAT(CONCAT(T1."PrjCode",'-'),T1."PrjName") as "PrjName"
                from $db.OPRJ as T1
SQL;
            return Hana::query($sql);
        } else {
            return DB::connection('sap')
                ->table('OPRJ as T1')
                ->select(
                    'T1.PrjCode',
                    DB::raw("CONCAT(T1.PrjCode,'-',T1.PrjName) as PrjName")
                )
                ->get();
        }
    }
    public function HandleGetUserEmployee($value)
    {
        $params_sap = Management::where('group', 'accountability')->get();
        if ($params_sap->where('name', 'hana_enable')->first()->value == 'SI') {
            $db = Config::get('database.connections.hana.database');
            $value = str_replace("'", "''", (string) $value);
            $sql =
                <<<SQL
            select
                T1."CardCode" as "card_code",
                T1."CardName" as "card_name"
            from $db.OCRD as T1
            where T1."CardCode" = '$value'
SQL;
            return Hana::query($sql);
        } else {
            return DB::connection('sap')
                ->table('OCRD')
                ->select(
                    'CardCode as card_code',
                    'CardName as card_name'
                )
                ->where('CardCode', $value)
                ->get();
        }
    }
    public function HandleCreateAccountability(Request $request, $profile_id)
    {
        $profile = Profile::where('id', $profile_id)->firstOrFail();
        $employees = Employee::where('profile_id', $profile_id)->get();
        $accounts = $this->HandleBuildGeneralAccounts($profile->id);
        $data = [
            'profile' => $profile,
            'accounts' => $accounts,
            'employees' => $employees->count() == 0 ? $this->HandleGetUserEmployee(Auth::user()->card_code) : $employees
        ];

        // El diálogo "Nueva rendición" (lista de rendiciones) pide los mismos datos en JSON
        if ($this->HandleWantsDialogData($request)) {
            return response()->json($data);
        }

        Session::put('title', 'Nueva rendición');
        return Inertia::render('accountability/CreateAccountability', $data);
    }

    /** Petición JSON (axios) de un diálogo, no una visita de Inertia. */
    private function HandleWantsDialogData(Request $request): bool
    {
        return $request->wantsJson() && !$request->header('X-Inertia');
    }
    public function HandleGetEmployee($value)
    {
        if ($value === null || $value === '') {
            return null;
        }
        $params_sap = Management::where('group', 'accountability')->get();
        $hana = $params_sap->where('name', 'hana_enable')->first()->value == 'SI';
        if ($hana) {
            $db = Config::get('database.connections.hana.database');
            // HANA se consulta con SQL armado: se escapan las comillas
            $value = str_replace("'", "''", (string) $value);
            $sql =
                <<<SQL
            select
                T1."CardCode",
                T1."CardName"
            from $db.OCRD as T1
            where T1."CardCode" = '$value'
SQL;
            $query = Hana::query($sql);
            return isset($query[0]) ? $query[0] : [];
        } else {
            return DB::connection('sap')->table('OCRD')->select('CardCode', 'CardName')->where('CardCode', $value)->first();
        }
    }
    public function HandleDeleteAccountability($profile_id, $accountability_id)
    {
        $back = Redirect::route('panel.accountability.manage.index', $profile_id);
        // Solo el dueño, y solo en borrador o rechazada: una enviada o autorizada no se borra
        $accountability = Accountability::where('id', $accountability_id)->where('user_id', Auth::id())->firstOrFail();
        if ($accountability->status !== null && $accountability->status !== 'Rechazado') {
            return $back->with(['message' => "La rendición está {$accountability->status} y no se puede eliminar.", 'type' => 'negative']);
        }

        DB::transaction(function () use ($accountability) {
            $detailIds = AccountabilityDetail::where('accountability_id', $accountability->id)->pluck('id');
            // Los campos adicionales no se borran en cascada (FK sin cascade)
            AccountabilityField::whereIn('accountability_detail_id', $detailIds)->delete();
            AccountabilityDetail::whereIn('id', $detailIds)->delete();
            $accountability->delete();
        });

        // Inertia necesita una redirección: sin respuesta no se ejecuta onSuccess en el front
        return $back->with(['message' => 'Rendición eliminada correctamente', 'type' => 'positive']);
    }
    public function HandleStoreAccountability(AccountabilityRequest $request, $profile_id)
    {
        ['code' => $acctCode, 'name' => $aliasName] = $this->HandleParseAccountKey($request->account);
        $account = GeneralAccounts::where('account_code', $acctCode)->first();
        $params_sap = Management::where('group', 'accountability')->get();
        $hana = $params_sap->where('name', 'hana_enable')->first()->value == 'SI';
        $profile = Profile::where('id', $profile_id)->first();

        $employee_name = null;
        $employee_code = null;
        if (!$profile->sin_empleado) {
            $employee = $this->HandleGetEmployee($request->employee);
            if (empty($employee)) {
                return Redirect::back()->withErrors(['employee' => 'El empleado no existe como socio de negocio en SAP.']);
            }
            $employee_name = data_get($employee, 'CardName');
            $employee_code = data_get($employee, 'CardCode');
        }

        $accountability = Accountability::create([
            'profile_id' => $profile_id,
            'user_id' => $request->user()->id,
            'employee_name' => $employee_name,
            'employee_code' => $employee_code,
            'account_code' => $acctCode,
            'account_name' => $aliasName ?? ($account->alias ?? $account->account_name),
            'total' => $request->total,
            'description' => $request->description,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
        ]);
        Session::flash('message', "Rendición creada correctamente. Ahora agregue sus documentos.");
        Session::flash('type', 'positive');
        // Siguiente paso natural: registrar los documentos de la rendición
        return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $accountability->id]);
    }
    public function HandleConsultaFactura(Request $request)
    {
        $request->validate([
            'url' => 'required|url',
        ]);

        $parsedUrl = parse_url($request->url);

        if (!isset($parsedUrl['query'])) {
            return response()->json(['error' => 'URL inválida: no contiene parámetros'], 422);
        }

        parse_str($parsedUrl['query'], $params);

        $nit = $params['nit'] ?? null;
        $cuf = $params['cuf'] ?? null;
        $numero = $params['numero'] ?? null;
        $t = $params['t'] ?? null;

        if (!$nit || !$cuf || !$numero) {
            return response()->json(['error' => 'URL inválida: faltan parámetros (nit, cuf, numero)'], 422);
        }

        try {
            $origin_url = config('services.siat.origin');
            $api_url = config('services.siat.api');

            $response = Http::withoutVerifying()->withHeaders([
                'Accept' => 'application/json, text/plain, */*',
                'Origin' => $origin_url,
                'Referer' => $origin_url . '/',
            ])->put($api_url, [
                        'cuf' => $cuf,
                        'nitEmisor' => (int) $nit,
                        'numeroFactura' => (int) $numero,
                    ]);

            if ($response->failed()) {
                Log::warning('SIAT respondió con error al consultar una factura', [
                    'status' => $response->status(),
                    'nit' => $nit,
                    'numero' => $numero,
                ]);
                return response()->json(['error' => 'El servicio de Impuestos Nacionales (SIAT) no respondió correctamente. Intente nuevamente en unos minutos o cargue los datos manualmente.'], 502);
            }

            $json = $response->json();

            if (!($json['transaccion'] ?? false)) {
                $msg = $json['mensajes'][0]['descripcion'] ?? 'El SIAT no encontró la factura. Verifique el código QR o cargue los datos manualmente.';
                return response()->json(['error' => $msg], 422);
            }

            return response()->json($json['objeto']);
        } catch (\Exception $e) {
            Log::error('No se pudo conectar con SIAT', ['error' => $e->getMessage()]);
            return response()->json(['error' => 'No se pudo conectar con el SIAT. Verifique su conexión e intente nuevamente, o cargue los datos manualmente.'], 502);
        }
    }
    public function HandleUpdateAccountability(AccountabilityRequest $request, $profile_id)
    {
        if ($locked = $this->HandleRejectIfLocked($profile_id, $request->id)) {
            return $locked;
        }
        ['code' => $acctCode, 'name' => $aliasName] = $this->HandleParseAccountKey($request->account);
        $account = GeneralAccounts::where('account_code', $acctCode)->first();
        $profile = Profile::where('id', $profile_id)->first();

        $employee_name = null;
        $employee_code = null;
        if (!$profile->sin_empleado) {
            $employee = $this->HandleGetEmployee($request->employee);
            if (empty($employee)) {
                return Redirect::back()->withErrors(['employee' => 'El empleado no existe como socio de negocio en SAP.']);
            }
            $employee_name = data_get($employee, 'CardName');
            $employee_code = data_get($employee, 'CardCode');
        }

        Accountability::findOrFail($request->id)->fill([
            'employee_name' => $employee_name,
            'employee_code' => $employee_code,
            'account_code' => $acctCode,
            'account_name' => $aliasName ?? ($account->alias ?? $account->account_name),
            'total' => $request->total,
            'description' => $request->description,
            'start_date' => $request->start_date,
            'end_date' => $request->end_date,
        ])->save();
        Session::flash('message', "Rendición actualizada correctamente");
        Session::flash('type', 'positive');
        if ($request->input('return_to') === 'detail') {
            return Redirect::route('panel.accountability.manage.detail.index', [$profile_id, $request->id]);
        }
        return Redirect::route('panel.accountability.manage.index', $profile_id);
    }
    public function HandleEditAccountability(Request $request, $profile_id, $acc_id)
    {
        $wantsDialog = $this->HandleWantsDialogData($request);
        if ($wantsDialog) {
            // Mismo control que HandleRejectIfLocked, pero sin dejar un aviso en la sesión
            $owned = Accountability::where('id', $acc_id)->where('user_id', Auth::id())->firstOrFail();
            if ($owned->status !== null && $owned->status !== 'Rechazado') {
                return response()->json([
                    'message' => "La rendición está {$owned->status} y ya no se puede modificar.",
                ], 423);
            }
        } elseif ($locked = $this->HandleRejectIfLocked($profile_id, $acc_id)) {
            return $locked;
        }
        $profile = Profile::where('id', $profile_id)->firstOrFail();
        $accounts = $this->HandleBuildGeneralAccounts($profile->id);
        $accountability = Accountability::where('id', $acc_id)->first();
        $accountability->account = $this->HandleMatchAccountKey($accounts, $accountability->account_code, $accountability->account_name);
        $accountability->employee = $accountability->employee_code;
        $employees = Employee::where('profile_id', $profile_id)->get();
        $data = [
            'profile' => $profile,
            'accounts' => $accounts,
            'accountability' => $accountability,
            'employees' => $employees->count() == 0 ? $this->HandleGetUserEmployee(Auth::user()->card_code) : $employees
        ];

        // El diálogo "Editar datos" (detalle y lista de rendiciones) pide los mismos datos en JSON
        if ($wantsDialog) {
            return response()->json($data);
        }

        Session::put('title', 'Editar rendición');
        return Inertia::render('accountability/EditAccountability', $data);
    }

    private function HandleBuildGeneralAccounts(int $profileId): \Illuminate\Support\Collection
    {
        $rows = GeneralAccounts::select('account_code', 'format_code', 'account_name', 'alias')
            ->where('profile_id', $profileId)->get();
        $allAliases = AccountAlias::whereIn('acct_code', $rows->pluck('account_code'))
            ->get()->groupBy('acct_code');
        return $rows->flatMap(function ($row) use ($allAliases) {
            $aliases = $allAliases[$row->account_code] ?? collect();
            if ($aliases->isEmpty()) {
                $display = $row->alias ?? $row->account_name;
                return [(object)['key' => $row->account_code, 'account_code' => $row->account_code, 'account_name' => $display, 'label' => $display]];
            }
            return $aliases->map(fn($al) => (object)[
                'key' => $row->account_code . '||' . $al->alias, 'account_code' => $row->account_code, 'account_name' => $al->alias, 'label' => $al->alias,
            ])->all();
        })->values();
    }

    private function HandleBuildDetailAccounts(int $profileId): \Illuminate\Support\Collection
    {
        $rows = DetailAccounts::select('account_code', 'format_code', 'account_name', 'alias')
            ->where('profile_id', $profileId)->get();
        $allAliases = AccountAlias::whereIn('acct_code', $rows->pluck('account_code'))
            ->get()->groupBy('acct_code');
        return $rows->flatMap(function ($row) use ($allAliases) {
            $aliases = $allAliases[$row->account_code] ?? collect();
            if ($aliases->isEmpty()) {
                $display = $row->alias ?? $row->account_name;
                return [(object)['key' => $row->account_code, 'account_code' => $row->account_code, 'account_name' => $display, 'label' => $display]];
            }
            return $aliases->map(fn($al) => (object)[
                'key' => $row->account_code . '||' . $al->alias, 'account_code' => $row->account_code, 'account_name' => $al->alias, 'label' => $al->alias,
            ])->all();
        })->values();
    }

    private function HandleParseAccountKey(string $key): array
    {
        $parts = explode('||', $key, 2);
        return ['code' => $parts[0], 'name' => count($parts) > 1 ? $parts[1] : null];
    }

    private function HandleMatchAccountKey(\Illuminate\Support\Collection $accounts, string $acctCode, ?string $acctName): string
    {
        return $accounts->first(fn($a) => $a->account_code === $acctCode && $a->account_name === $acctName)?->key ?? $acctCode;
    }
}
