<?php

namespace App\Models;

use App\Audit\Auditable;
use App\Domain\Fees\Decimals;
use App\Enums\AssemblyStatus;
use App\Enums\AssemblyTemplate;
use App\Enums\AssemblyType;
use App\Tenancy\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Assembly extends Model
{
    use Auditable, BelongsToTenant, HasUuids;

    protected array $auditIgnore = ['quorum_reached_pct'];

    protected $fillable = [
        'building_id', 'parent_assembly_id', 'type', 'template', 'status', 'scheduled_at', 'location', 'meeting_url', 'meeting_note', 'called_by_person_id', 'invitation_posted_at', 'urgent_reason', 'non_attendance_voting', 'non_attendance_ends_on', 'meeting_ended_at',
        'invitation_sent_at', 'agenda_notes', 'quorum_required_bp', 'quorum_base_bp', 'dominant_owner_person_id', 'dominant_owner_pct', 'majority_bp', 'notice_days', 'quorum_reached_pct', 'quorum_reached', 'total_ideal_parts',
        'held_at', 'closed_at', 'protocol_notice_posted_at', 'protocol_notice_place', 'protocol_notice_witness', 'cancel_reason', 'created_by',
    ];

    protected $attributes = ['status' => 'draft', 'quorum_required_bp' => 5100, 'majority_bp' => 5000, 'notice_days' => 7];

    protected function casts(): array
    {
        return [
            'type' => AssemblyType::class,
            'template' => AssemblyTemplate::class,
            'status' => AssemblyStatus::class,
            'scheduled_at' => 'datetime',
            'invitation_posted_at' => 'datetime',
            'invitation_sent_at' => 'datetime',
            'held_at' => 'datetime',
            'closed_at' => 'datetime',
            'meeting_ended_at' => 'datetime',
            'non_attendance_voting' => 'boolean',
            'non_attendance_ends_on' => 'date',
            'protocol_notice_posted_at' => 'datetime',
            'quorum_reached' => 'boolean',
            'quorum_reached_pct' => 'float',
            'total_ideal_parts' => 'decimal:6',
            'dominant_owner_pct' => 'float',
        ];
    }

    public function dominantOwner(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'dominant_owner_person_id');
    }

    /** The whole the quorum is counted against, in millionths: frozen when the assembly was closed, until then what the building's units add up to. */
    public function totalIdealPartsMicro(): int
    {
        return $this->total_ideal_parts !== null ? Decimals::toScaledInt($this->total_ideal_parts, 6) : Building::findOrFail($this->building_id)->totalIdealPartsMicro();
    }

    public function totalIdealParts(): string
    {
        return Building::microToDecimal($this->totalIdealPartsMicro());
    }

    public function building(): BelongsTo
    {
        return $this->belongsTo(Building::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_assembly_id');
    }

    public function repeatSession(): HasOne
    {
        return $this->hasOne(self::class, 'parent_assembly_id');
    }

    public function calledBy(): BelongsTo
    {
        return $this->belongsTo(Person::class, 'called_by_person_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(AgendaItem::class)->orderBy('position');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(AssemblyAttendance::class);
    }

    /** The protocol is made within 7 days of the meeting (ЗУЕС чл. 16, ал. 6) and the notice that it is ready is posted in the same term (ал. 7). */
    public const PROTOCOL_DAYS = 7;

    public function protocolDueOn(): CarbonImmutable
    {
        // After a non-attendance voting the 7 days run from the end of the voting period (чл. 16, ал. 6), not from the meeting.
        $from = $this->non_attendance_voting && $this->non_attendance_ends_on ? $this->non_attendance_ends_on : ($this->held_at ?? $this->scheduled_at);

        return CarbonImmutable::instance($from)->startOfDay()->addDays(self::PROTOCOL_DAYS);
    }

    /** Declarations of a unit that voted without attending (ЗУЕС чл. 17а): 7 days after the meeting. */
    public const NON_ATTENDANCE_DAYS = 7;

    public function nonAttendanceWindowEnds(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->held_at ?? $this->scheduled_at)->startOfDay()->addDays(self::NON_ATTENDANCE_DAYS);
    }

    /** Are declarations still accepted? */
    public function acceptsDeclarations(): bool
    {
        return $this->non_attendance_voting && $this->non_attendance_ends_on !== null && ! today()->gt($this->non_attendance_ends_on);
    }

    public function declarations(): HasMany
    {
        return $this->hasMany(AbsenteeDeclaration::class);
    }

    /** The content of the protocol may be contested in writing within 7 days of the notice (ал. 9); for someone who is away, within a month. */
    public function contestUntil(bool $absent = false): ?CarbonImmutable
    {
        if ($this->protocol_notice_posted_at === null) {
            return null;
        }

        $posted = CarbonImmutable::instance($this->protocol_notice_posted_at)->startOfDay();

        return $absent ? $posted->addMonthNoOverflow() : $posted->addDays(7);
    }

    /** An owner may ask the court to cancel an unlawful decision within 30 days of receiving it by the notice (чл. 40, ал. 2). */
    public function courtUntil(): ?CarbonImmutable
    {
        return $this->protocol_notice_posted_at === null ? null : CarbonImmutable::instance($this->protocol_notice_posted_at)->startOfDay()->addDays(30);
    }

    /** Agenda and details can only change before the meeting starts. */
    public function isEditable(): bool
    {
        return in_array($this->status, [AssemblyStatus::Draft, AssemblyStatus::Invited], true);
    }

    /** The assembly can also be followed and voted in online (a video conference link was given). */
    public function hasVideo(): bool
    {
        return filled($this->meeting_url);
    }

    public function isRepeat(): bool
    {
        return $this->parent_assembly_id !== null;
    }
}
