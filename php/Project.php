<?php

/**
 * Class for all project associated methods.
 * 
 * This file is part of the OSIRIS package.
 * Copyright (c) 2026 Julia Koblitz, OSIRIS Solutions GmbH
 * 
 * @package OSIRIS
 * @since 1.2.2
 * 
 * @copyright	Copyright (c) 2026 Julia Koblitz, OSIRIS Solutions GmbH
 * @author		Julia Koblitz <julia.koblitz@osiris-solutions.de>
 * @license     MIT
 */

require_once "DB.php";
require_once "Vocabulary.php";
require_once "Country.php";
require_once "Groups.php";

class Project extends Vocabulary
{
    public $project = array();
    public $isProposal = false;

    public $FIELDS = [];
    // default fields that cannot be excluded from a project type
    public const CORE_FIELDS = ['type', 'name', 'title', 'status'];
    private $customFields;

    public const PHASES = [
        [
            'id' => 'preparation',
            'name' => 'In preparation',
            'name_de' => 'In Vorbereitung',
            'color' => 'muted',
            'type' => 'proposal'
        ],
        [
            'id' => 'proposed',
            'name' => 'Proposed',
            'name_de' => 'Beantragt',
            'color' => 'signal',
            'type' => 'proposal'
        ],
        [
            'id' => 'review',
            'name' => 'Under review',
            'name_de' => 'In Begutachtung',
            'color' => 'warning',
            'type' => 'proposal'
        ],
        [
            'id' => 'approved',
            'name' => 'Approved',
            'name_de' => 'Bewilligt',
            'color' => 'success',
            'type' => 'proposal'
        ],
        [
            'id' => 'rejected',
            'name' => 'Rejected',
            'name_de' => 'Abgelehnt',
            'color' => 'danger',
            'type' => 'proposal'

        ],
        [
            'id' => 'project',
            'name' => 'Project',
            'name_de' => 'Projekt',
            'color' => 'primary',
            'type' => 'project'
        ]
    ];

    public const TYPE = [
        'Drittmittel' => 'Drittmittel',
        'Stipendium' => 'Stipendium',
        'Eigenfinanziert' => 'Eigenfinanziert',
        'Teilprojekt' => 'Teilprojekt',
        'other' => 'Sonstiges',
    ];

    public const FUNDING = [
        'funding' => 'Förderung',
        'scholarship' => 'Stipendium',
        'self_funded' => 'Eigenfinanziert',
        'subproject' => 'Teilprojekt',
        'other' => 'Sonstiges',
    ];

    public const COLLABORATOR = [
        'Education' => 'Bildung',
        'Healthcare' => 'Gesundheit',
        'Company' => 'Unternehmen',
        'Archive' => 'Archiv',
        'Nonprofit' => 'Nonprofit',
        'Government' => 'Regierung',
        'Facility' => 'Einrichtung',
        'Other' => 'Sonstiges',
    ];

    // public const INHERITANCE = [
    //     'status',
    //     'website',
    //     'grant_sum',
    //     'grant_income',
    //     'funder',
    //     'funding_organization',
    //     'grant_sum_proposed',
    //     'grant_income_proposed',
    //     'purpose',
    //     'role',
    //     'coordinator',
    // ];
    // public const INHERITANCE_PUBLIC = [
    //     'website',
    //     'funder',
    //     'funding_organization',
    //     'purpose',
    //     'role',
    //     'coordinator',
    //     'collaborators'
    // ];

    function __construct($project = null)
    {
        parent::__construct();

        $this->initFields();

        if ($project !== null)
            $this->project = $project;
    }

    /**
     * Normalize external applicants (persons outside the institute) posted from the proposal form.
     * Stored separately from `applicants`, which holds usernames of institute members only.
     */
    public static function cleanExternalApplicants($list): array
    {
        $clean = [];
        foreach ($list ?? [] as $ext) {
            if (!is_array($ext)) continue;
            $last = trim(strval($ext['last'] ?? ''));
            if ($last === '') continue;
            $clean[] = [
                'last' => $last,
                'first' => trim(strval($ext['first'] ?? '')),
                'affiliation' => trim(strval($ext['affiliation'] ?? '')),
            ];
        }
        return $clean;
    }

    /**
     * Usernames from the `applicants` field, without empty entries and duplicates.
     */
    public static function cleanApplicants($list): array
    {
        $clean = [];
        foreach (DB::doc2Arr($list ?? []) as $u) {
            $u = trim(strval($u));
            if ($u !== '' && !in_array($u, $clean)) $clean[] = $u;
        }
        return $clean;
    }

    /**
     * Usernames of all persons with the role "applicant", in list order.
     */
    public static function applicantsFromPersons($persons): array
    {
        $applicants = [];
        foreach (DB::doc2Arr($persons ?? []) as $p) {
            $p = DB::doc2Arr($p);
            if (($p['role'] ?? '') == 'applicant' && !empty($p['user'])) $applicants[] = $p['user'];
        }
        return self::cleanApplicants($applicants);
    }

    /**
     * Align `persons` with the `applicants` field of a proposal: applicants get the role
     * "applicant" (an existing entry with another role is promoted), persons who are no
     * longer applicants lose their applicant entry, all other persons stay untouched.
     * Applicants come first, in the order of the field.
     */
    public static function syncApplicantPersons($persons, array $applicants, $DB, $Groups): array
    {
        $by_user = [];
        $others = [];
        foreach (DB::doc2Arr($persons ?? []) as $p) {
            $p = DB::doc2Arr($p);
            $user = $p['user'] ?? null;
            if (empty($user)) continue;
            if (in_array($user, $applicants)) {
                // keep the first entry of an applicant (with its units)
                if (!isset($by_user[$user])) $by_user[$user] = $p;
            } elseif (($p['role'] ?? '') != 'applicant') {
                $others[] = $p;
            }
        }
        $result = [];
        foreach ($applicants as $user) {
            $p = $by_user[$user] ?? [
                'user' => $user,
                'name' => $DB->getNameFromId($user),
                'units' => array_values(array_map(fn($u) => $u['unit'], $Groups->getPersonUnit($user))),
            ];
            $p['role'] = 'applicant';
            $result[] = $p;
        }
        return array_merge($result, $others);
    }

    /**
     * Whether a phase (e.g. "review") is configured and not disabled for a project type.
     */
    public static function isPhaseEnabled($projectType, $phase): bool
    {
        foreach (DB::doc2Arr($projectType['phases'] ?? []) as $p) {
            if (($p['id'] ?? null) == $phase) return !($p['disabled'] ?? false);
        }
        return false;
    }

    public const MONEY_FIELDS = [
        'grant_sum_proposed',
        'grant_income_proposed',
        'grant_subproject_proposed',
        'grant_sum',
        'grant_income',
        'grant_subproject',
    ];

    /**
     * Parse a free-text amount ("569.405,00", "1,296,800", "227.116 €", "ca. 350.000")
     * into a number. A separator followed by exactly three digits is treated as
     * thousands separator, otherwise as decimal separator. Keep in sync with
     * parseMoney() in pages/proposals/edit.php.
     */
    public static function parseMoney($value)
    {
        if ($value === null || is_int($value) || is_float($value)) return $value;
        $value = trim(strval($value));
        if ($value === '') return null;
        $s = preg_replace('/[^\d,.\-]/', '', $value);
        if (!preg_match('/\d/', $s)) return $value;
        $negative = str_starts_with($s, '-');
        $s = str_replace('-', '', $s);

        $has_comma = str_contains($s, ',');
        $has_dot = str_contains($s, '.');
        if ($has_comma && $has_dot) {
            // the last separator is the decimal one
            $dec = strrpos($s, ',') > strrpos($s, '.') ? ',' : '.';
            $s = str_replace($dec == ',' ? '.' : ',', '', $s);
            $s = str_replace($dec, '.', $s);
        } elseif ($has_comma || $has_dot) {
            $sep = $has_comma ? ',' : '.';
            $parts = explode($sep, $s);
            $last = array_pop($parts);
            $middle_ok = count(array_filter(array_slice($parts, 1), fn($p) => strlen($p) != 3)) == 0;
            if (strlen($last) == 3 && $middle_ok) {
                $s = implode('', $parts) . $last;
            } else {
                $s = implode('', $parts) . '.' . $last;
            }
        }
        $num = floatval($s);
        if ($negative) $num = -$num;
        return floor($num) == $num ? intval($num) : round($num, 2);
    }

    /**
     * Build the collaborators list from form values
     * (values[collaborators][organization][] and values[collaborators][role][]).
     */
    public static function collaboratorsFromForm($values, $DB): array
    {
        $collaborators = [];
        $orgs = $values['organization'] ?? [];
        $roles = $values['role'] ?? [];
        foreach ($orgs as $i => $org) {
            if (!DB::is_ObjectID(strval($org))) continue;
            $collaborators[] = [
                'organization' => $DB->to_ObjectID(strval($org)),
                'role' => strval($roles[$i] ?? 'partner'),
            ];
        }
        return $collaborators;
    }

    public function initFields()
    {
        // get all fields from file data/project-fields.json
        $fields = json_decode(file_get_contents(BASEPATH . '/data/project-fields.json'), true);
        if (empty($fields)) return;
        $this->FIELDS = [];
        foreach ($fields as $field) {
            $this->FIELDS[$field['id']] = [
                'id' => $field['id'],
                'en' => $field['en'],
                'de' => $field['de'],
                'kdsf' => $field['kdsf'] ?? null,
                'custom' => false,
                "scope" => $field['scope'] ?? [],
                'order' => $field['order'] ?? 99,
            ];
        }

        $custom_fields = $this->db->adminFields->find();
        foreach ($custom_fields as $field) {
            $this->FIELDS[$field['id']] = [
                'id' => $field['id'],
                'en' => $field['name'],
                'de' => $field['name_de'],
                'kdsf' => null,
                'custom' => true,
                'format' => $field['format'] ?? 'string',
                'scope' => ["project" => false, "proposed" => false, "approved" => false],
                'order' => $field['order'] ?? 99,
            ];
        }

        // check if topics are enabled
        $topics = $this->db->adminFeatures->findOne(['feature' => 'topics']);
        if ($topics['enabled'] ?? false) {
            $label = $this->db->adminGeneral->findOne(['key' => 'topics_label']);
            if (empty($label) || empty($label['value'])) $label = ['en' => 'Research topics', 'de' => 'Forschungsbereiche'];
            else $label = $label['value'];
            $this->FIELDS['topics'] = [
                'id' => 'topics',
                'en' => $label['en'],
                'de' => $label['de'],
                'required' => false,
                'kdsf' => null,
                'scope' => ["project" => false, "proposed" => false, "approved" => false],
                'order' => $field['order'] ?? 99,
            ];
        }

        // order by 'order'
        uasort($this->FIELDS, function ($a, $b) {
            return $a['order'] <=> $b['order'];
        });
    }

    public function isProposal()
    {
        return $this->isProposal;
    }

    public function getProjectType($id)
    {
        $filter = [
            'id' => $id
        ];
        $type = $this->db->adminProjects->findOne($filter);
        return DB::doc2Arr($type);
    }

    public function getProjectTypes($include_hidden = false)
    {
        $filter = [];
        if (!$include_hidden) $filter = ['disabled' => ['$ne' => true]];
        return $this->db->adminProjects->find($filter, ['sort' => ['updated' => -1]])->toArray();
    }

    /**
     * Access rules of proposal types.
     *
     * A type can be restricted with the option `access_roles` (list of roles).
     * For restricted types, `proposals.view` and `proposals.edit` do not grant
     * access: only members of these roles and the persons of the proposal
     * (creator, applicants) can see it. Members of these roles review it.
     *
     * With `restrict_status_own`, `proposals.status-own` only allows to submit
     * or withdraw an own proposal; all other status changes need a reviewer.
     */
    private static $typeAccessRules = null;

    public static function getTypeAccessRules()
    {
        if (self::$typeAccessRules !== null) return self::$typeAccessRules;
        global $osiris;
        $db = $osiris ?? (new DB)->db;
        $rules = [];
        $types = $db->adminProjects->find([], ['projection' => ['id' => 1, 'access_roles' => 1, 'restrict_status_own' => 1]]);
        foreach ($types as $t) {
            $rules[$t['id']] = [
                'access_roles' => array_values(array_filter(DB::doc2Arr($t['access_roles'] ?? []))),
                'restrict_status_own' => boolval($t['restrict_status_own'] ?? false)
            ];
        }
        self::$typeAccessRules = $rules;
        return $rules;
    }

    public static function getRestrictedTypes()
    {
        $rules = array_filter(self::getTypeAccessRules(), function ($r) {
            return !empty($r['access_roles']);
        });
        return array_keys($rules);
    }

    public static function isRestrictedType($type)
    {
        return in_array($type, self::getRestrictedTypes());
    }

    public static function hasTypeAccess($type, $Settings)
    {
        $roles = self::getTypeAccessRules()[$type]['access_roles'] ?? [];
        return !empty(array_intersect($roles, $Settings->roles));
    }

    public static function isOwnProposal($proposal, $username = null)
    {
        $username = $username ?? ($_SESSION['username'] ?? null);
        if (empty($username)) return false;
        if (($proposal['created_by'] ?? null) == $username) return true;
        $persons = DB::doc2Arr($proposal['persons'] ?? []);
        return in_array($username, array_map('strval', array_column($persons, 'user')));
    }

    /**
     * Permissions of the current user on a proposal.
     *
     * @param array|object $proposal
     * @param Settings $Settings
     * @return array view, edit, status, review, delete, own
     */
    public static function getProposalPermissions($proposal, $Settings)
    {
        $type = $proposal['type'] ?? 'third-party';
        $own = self::isOwnProposal($proposal);
        if (self::isRestrictedType($type)) {
            $review = self::hasTypeAccess($type, $Settings);
            $view = $own || $review;
            $edit = $review || ($own && $Settings->hasPermission('proposals.edit-own'));
            $delete = ($review && $Settings->hasPermission('proposals.delete')) || ($own && $Settings->hasPermission('proposals.delete-own'));
        } else {
            $review = $Settings->hasPermission('proposals.edit');
            $edit = $review || ($own && $Settings->hasPermission('proposals.edit-own')) || ($proposal['created_by'] ?? null) == ($_SESSION['username'] ?? '');
            $view = $own || $edit || $Settings->hasPermission('proposals.view') || $Settings->hasPermission('proposals.finance') || $Settings->hasPermission('nagoya.view');
            $delete = $Settings->hasPermission('proposals.delete') || ($own && $Settings->hasPermission('proposals.delete-own'));
        }
        return [
            'own' => $own,
            'view' => $view,
            'edit' => $edit,
            'status' => $review || ($own && $Settings->hasPermission('proposals.status-own')),
            'review' => $review,
            'delete' => $delete
        ];
    }

    /**
     * Check if the current user may change the status of a proposal.
     */
    public static function canChangeStatus($proposal, $to, $Settings)
    {
        $perm = self::getProposalPermissions($proposal, $Settings);
        $from = $proposal['status'] ?? 'proposed';
        if ($from == $to) return $perm['edit'];
        if ($perm['review']) return true;
        if (!$perm['status']) return false;
        $type = $proposal['type'] ?? 'third-party';
        if (!(self::getTypeAccessRules()[$type]['restrict_status_own'] ?? false)) return true;
        // own proposals can only be submitted or withdrawn
        return ($from == 'preparation' && $to == 'proposed')
            || ($to == 'withdrawn' && in_array($from, ['preparation', 'proposed', 'review']));
    }

    /**
     * MongoDB filter for all proposals the current user may see in lists.
     * Returns an empty array if no restriction applies.
     */
    public static function getProposalListFilter($Settings)
    {
        $username = $_SESSION['username'] ?? '';
        $own = [['created_by' => $username], ['persons.user' => $username]];
        $restricted = self::getRestrictedTypes();
        $allowed = array_values(array_filter($restricted, function ($t) use ($Settings) {
            return self::hasTypeAccess($t, $Settings);
        }));
        $denied = array_values(array_diff($restricted, $allowed));
        if ($Settings->hasPermission('proposals.view')) {
            if (empty($denied)) return [];
            return ['$or' => array_merge([['type' => ['$nin' => $denied]]], $own)];
        }
        if (empty($allowed)) return ['$or' => $own];
        return ['$or' => array_merge([['type' => ['$in' => $allowed]]], $own)];
    }

    /**
     * MongoDB filter that excludes restricted proposal types, e.g. from statistics and reports.
     */
    public static function getUnrestrictedTypesFilter()
    {
        $restricted = self::getRestrictedTypes();
        if (empty($restricted)) return [];
        return ['type' => ['$nin' => $restricted]];
    }

    /**
     * Messages (and optionally emails) on status changes of a proposal.
     *
     * Options of the project type:
     * - notification_submitted (role:… or user:…) is notified when a proposal is
     *   submitted (status "proposed") or withdrawn; notification_submitted_email
     * - notification_status: applicants (creator and persons) are notified when
     *   the status changes to review, approved, rejected or withdrawn; notification_status_email
     *
     * @return array usernames that received a message
     */
    public static function notifyStatusChange($proposal, $values, $type, $actor = [])
    {
        $status = $values['status'] ?? null;
        if (empty($status) || $status == ($proposal['status'] ?? null)) return [];

        $DB = new DB;
        $id = strval($proposal['_id']);
        $name = e($values['name'] ?? $proposal['name'] ?? '');
        $me = $_SESSION['username'] ?? '';
        $by = e(trim(($actor['first'] ?? '') . ' ' . ($actor['last'] ?? '')));
        $label = ['en' => ucfirst($status), 'de' => ucfirst($status)];
        foreach (self::PHASES as $phase) {
            if ($phase['id'] == $status) $label = ['en' => $phase['name'], 'de' => $phase['name_de']];
        }
        if ($status == 'withdrawn') $label = ['en' => 'Withdrawn', 'de' => 'Zurückgezogen'];

        $link = "/proposals/view/$id";
        $messages = [];
        // reviewers: submitted or withdrawn
        if (in_array($status, ['proposed', 'withdrawn']) && !empty($type['notification_submitted'] ?? null)) {
            $users = $DB->getMessageGroup($type['notification_submitted']);
            if ($status == 'proposed') {
                $en = "A proposal has been submitted by $by: <b>$name</b>";
                $de = "Ein Antrag wurde eingereicht von $by: <b>$name</b>";
            } else {
                $en = "A proposal has been withdrawn by $by: <b>$name</b>";
                $de = "Ein Antrag wurde zurückgezogen von $by: <b>$name</b>";
            }
            $messages[] = [$users, $en, $de, !empty($type['notification_submitted_email'] ?? false)];
        }
        // applicants: decisions and review
        if (in_array($status, ['review', 'approved', 'rejected', 'withdrawn']) && !empty($type['notification_status'] ?? false)) {
            $users = array_map('strval', array_column(DB::doc2Arr($proposal['persons'] ?? []), 'user'));
            $users[] = $proposal['created_by'] ?? null;
            $en = "The status of your proposal <b>$name</b> has been changed to <b>{$label['en']}</b> by $by";
            $de = "Der Status deines Antrags <b>$name</b> wurde von $by geändert auf <b>{$label['de']}</b>";
            $messages[] = [$users, $en, $de, !empty($type['notification_status_email'] ?? false)];
        }

        $notified = [];
        foreach ($messages as [$users, $en, $de, $email]) {
            $users = array_values(array_unique(array_filter($users, function ($u) use ($me, $notified) {
                return !empty($u) && $u != $me && !in_array($u, $notified);
            })));
            if (empty($users)) continue;
            foreach ($users as $u) {
                $DB->addMessage($u, $en, $de, 'proposal', $link);
            }
            $notified = array_merge($notified, $users);
            if (!$email) continue;

            include_once BASEPATH . "/php/MailSender.php";
            $html = '<p>' . $de . '</p><p>' . $en . '</p>';
            if (!empty($values['comment'] ?? null) && in_array($status, ['approved', 'rejected'])) {
                $html .= '<p><b>Kommentar / Comment:</b><br>' . nl2br(e($values['comment'])) . '</p>';
            }
            $subject = '[OSIRIS] Antrag / Proposal: ' . html_entity_decode(strip_tags($name)) . ' – ' . $label['de'] . ' / ' . $label['en'];
            $recipients = $DB->db->persons->find(
                ['username' => ['$in' => $users], 'is_active' => ['$ne' => false], 'mail' => ['$exists' => true, '$ne' => '']],
                ['projection' => ['mail' => 1]]
            );
            foreach ($recipients as $r) {
                sendMail($r['mail'], $subject, buildNotificationMail($label['de'] . ' / ' . $label['en'], $html, 'Antrag ansehen / View proposal', $link));
            }
        }
        return $notified;
    }

    public function getFields($type_id, $phase = 'all')
    {
        $type = $this->db->adminProjects->findOne(['id' => $type_id]);
        if (empty($type)) return [];
        $phases = $type['phases'] ?? [];

        $fields = [];
        foreach ($phases as $p) {
            if ($p['id'] == $phase || $phase == 'all') {
                $fields = $p['modules'] ?? [];
                break;
            }
        }
        $fields = DB::doc2Arr($fields);
        // types can exclude default fields that do not fit (option `exclude_default_fields`)
        $excluded = array_diff(DB::doc2Arr($type['exclude_default_fields'] ?? []), self::CORE_FIELDS);
        foreach ($this->FIELDS as $key => $value) {
            if (in_array($key, $excluded)) continue;
            $scope = $value['scope'] ?? [];
            if (array_key_exists($phase, $scope) && $scope[$phase] === true) {
                $fields[] = [
                    'module' => $key,
                    'required' => true
                ];
            }
        }
        // sort by 'order' in $this->FIELDS
        usort($fields, function ($a, $b) {
            $a_order = $this->FIELDS[$a['module']]['order'] ?? 0;
            $b_order = $this->FIELDS[$b['module']]['order'] ?? 0;
            return $a_order <=> $b_order;
        });
        return $fields;
    }

    /**
     * Section headings are custom fields without a value.
     */
    public function isHeadingField($key)
    {
        return ($this->FIELDS[$key]['format'] ?? '') == 'heading';
    }

    public function printLabel($key)
    {
        $field = $this->FIELDS[$key] ?? null;
        if (empty($field)) return $key;
        return lang($field['en'], $field['de'] ?? null);
    }

    public function getJointProject()
    {
        $isJoint = $this->project['joint_project'] ?? false;
        if (!$isJoint) {
            return lang('No', 'Nein');
        }
        $identifier = $this->project['joint_project_identifier'] ?? '-';
        $title = $this->project['joint_project_title'] ?? '-';
        $speaker = $this->project['joint_project_speaker'] ?? false;
        $return = '<div class="module">';
        $return .= '<h5 class="title m-0">' . e($title) . '</h5>';
        $return .= '<strong>' . lang('Identifier', 'Kennung') . ':</strong> ' . e($identifier) . '<br>';
        $return .= '<strong>' . lang('Speaker/Coordinator/Consortium leader role', 'Sprecher-/Koordinations-/Konsortialführungsrolle') . ':</strong> ' . ($speaker ? lang('Yes', 'Ja') : lang('No', 'Nein')) . '<br>';
        $return .= '</div>';
        return $return;
    }

    public function printField($field, $value, $portfolio = false)
    {
        $DB = new DB();
        $custom = $this->FIELDS[$field]['custom'] ?? false;
        if ($custom && is_bool($value)) {
            return $value ? lang('Yes', 'Ja') : lang('No', 'Nein');
        }
        if ($field == 'applicants') {
            $external = DB::doc2Arr($this->project['applicants_external'] ?? []);
            if (empty($value) && empty($external)) return '-';
        } else if (empty($value)) return '-';
        if ($custom) {
            // custom fields: translated list values, formatted dates, escaped text
            require_once BASEPATH . '/php/CustomFields.php';
            if (!isset($this->customFields)) $this->customFields = new CustomFields();
            $this->customFields->form = [$field => $value];
            return $this->customFields->value($field, '-');
        }
        switch ($field) {
            case 'type':
                return $this->getType('');
            case 'website':
                $url = str_replace('https://', '', $value);
                $url = str_replace('http://', '', $url);
                $url = str_replace('www.', '', $url);
                return '<a href="' . $value . '" target="_blank" class="link">' . $url . '</a>';
            case 'start':
            case 'end':
            case 'start_proposed':
            case 'end_proposed':
            case 'submission_date':
            case 'approval_date':
            case 'rejection_date':
                if ($field == 'start' && empty($value)) {
                    $value = $this->project['start_date'] ?? '';
                } elseif ($field == 'end' && empty($value)) {
                    $value = $this->project['end_date'] ?? '';
                }
                return Document::format_date($value);
            case 'joint_project':
                return $this->getJointProject();
            case 'countries':
            case 'research-countries':
                $lang = lang('name', 'name_de');
                $countriesList = '';

                foreach ($value ?? [] as $c) {
                    $iso = $c['iso'] ?? $c;
                    $role = '';
                    if (isset($c['role'])) {
                        $role = ' (' . $this->getCountryRole($c['role']) . ')';
                    }
                    $countriesList .= '<li>' . $this->getCountry($iso, $lang) . $role . '</li>';
                }
                return '<ul class="list signal mb-0">' . $countriesList . '</ul>';
            case 'purpose':
                return $this->getPurpose();
            case 'role':
                return $this->getRole();
            case 'status':
                return $this->getStatus();
            case 'funder':
                return $this->getFunder();
            case 'funding_number':
                return $this->getFundingNumbers('<br>');
            case 'funding_type':
                return $this->getFundingType();
            case 'funding_program_select':
                // translate via vocabulary
                return $this->getValue('funding-program', $value);
            case 'contact':
            case 'stipendiate':
            case 'scholar':
            case 'supervisor':
                if ($portfolio) {
                    $userid = $DB->getIDfromUsername($value);
                    return '<a href="' . ROOTPATH . '/person/' . ($userid) . '">' . $this->getNameFromId($value) . '</a>';
                }
                return '<a href="' . ROOTPATH . '/profile/' . ($value) . '">' . $this->getNameFromId($value) . '</a>';
            case 'persons':
                $value = DB::doc2Arr($value);
                $value = array_column($value, 'name');
                return implode(', ', $value);
            case 'units':
                $value = DB::doc2Arr($value);
                return implode(', ', $value);
            case 'units_manual':
                global $Groups;
                $list = '';
                foreach (DB::doc2Arr($value) as $unit) {
                    $name = isset($Groups) ? $Groups->getName($unit) : $unit;
                    $list .= '<li><a href="' . ROOTPATH . '/groups/view/' . urlencode($unit) . '">' . e($name) . '</a></li>';
                }
                return '<ul class="list mb-0">' . $list . '</ul>';
            case 'applicants':
                $applicants = DB::doc2Arr($value ?? []);
                $applicantsList = '';
                foreach ($applicants as $a) {
                    if ($portfolio) {
                        $applicantsList .= '<li>' . $DB->portfolioPersonLink($a) . '</li>';
                    } else {
                        $applicantsList .= '<li><a href="' . ROOTPATH . '/profile/' . ($a) . '">' . $this->getNameFromId($a) . '</a></li>';
                    }
                }
                foreach ($external as $ext) {
                    $ext = DB::doc2Arr($ext);
                    $name = e($ext['last'] ?? '') . (!empty($ext['first']) ? ', ' . e($ext['first']) : '');
                    $affiliation = !empty($ext['affiliation']) ? ' <small class="text-muted">(' . e($ext['affiliation']) . ')</small>' : '';
                    $applicantsList .= '<li>' . $name . $affiliation . ' <span class="badge muted font-size-10">' . lang('external', 'extern') . '</span></li>';
                }
                return '<ul class="list mb-0">' . $applicantsList . '</ul>';
            case 'grant_sum_proposed':
            case 'grant_income_proposed':
            case 'grant_sum':
            case 'grant_income':
                if (!is_numeric($value)) return $value;
                return number_format($value, 2, ',', '.') . ' €';
            case 'abstract':
            case 'abstract_de':
                // shorten 
                $abstract = $value;
                if (strlen($abstract) > 200) {
                    $abstract = '<div class="preview-text">' . $value . '</div>';
                    $abstract .= '<a class="text-muted font-size-12" onclick="$(this).prev().removeClass(\'preview-text\'); $(this).toggle()">' . lang('Show more', 'Mehr anzeigen') . '...</a>';
                }
                return $abstract;
            case 'kdsf-ffk':
                $return = '<ul class="list mb-0">';
                foreach ($value as $k) {
                    $kdsf = $this->getKDSF($k, 'labels');
                    if (empty($kdsf)) continue;
                    $return .= '<li>' . lang($kdsf['en'], $kdsf['de'] ?? null) . '</li>';
                }
                return $return . '</ul>';
            case 'public':
                if ($value) {
                    return '<span class="text-success"><i class="ph ph-check"></i> ' . lang('yes', 'ja') . '</span>';
                } else {
                    return '<span class="text-danger"><i class="ph ph-x"></i> ' . lang('no', 'nein') . '</span>';
                }
            case 'image':
                if (empty($value)) return '-';
                $image = '<img src="' . ROOTPATH . '/uploads/' . $value . '" class="img-fluid" alt="' . lang('Project image', 'Projektbild') . '">';
                return $image;
            case 'topics':
                $topics = DB::doc2Arr($value);
                $Settings = new Settings();
                return $Settings->printTopics($topics);
            case 'ressources':
                # { "material": "no", "material_details": null, "personnel": "no", "personnel_details": null, "room": "yes", "room_details": "1 Schreibtischarbeitsplatz", "other": "no", "other_details": null }
                $return = '<ul class="list mb-0">';
                foreach (
                    [
                        'material' => lang('Additional material resources', 'Zusätzliche Sachmittel'),
                        'personnel' => lang('Additional personnel resources', 'Zusätzliche Personalmittel'),
                        'room' => lang('Additional room capacities', 'Zusätzliche Raumkapazitäten'),
                        'other' => lang('Other resources', 'Sonstige Ressourcen')
                    ] as $res => $label
                ) {
                    if (isset($value[$res]) && $value[$res] == 'yes') {
                        $details = $value[$res . '_details'] ?? null;
                        if (!empty($details)) {
                            $details = '<br><small>' . $details . '</small>';
                        }
                        $return .= '<li>' . $label . $details . '</li>';
                    }
                }
                return $return . '</ul>';
            case 'tags':
                $tags = DB::doc2Arr($value);
                $return = '';
                $base = ($this->isProposal ? 'proposals' : 'projects');
                global $Settings;
                return $Settings->printTags($tags, $base);
                // foreach ($tags as $tag) {
                //     $return .= '<a class="badge primary mr-5 mb-5" href="' . ROOTPATH . '/' . $base . '#tags=' . urlencode($tag) . '">
                //         <i class="ph ph-tag"></i> ' . e($tag) . '
                //     </a>';
                // }
                return $return;
            case 'funding_organization':
            case 'scholarship':
            case 'university':
                $org = $this->db->organizations->findOne(['_id' => DB::to_ObjectID($value)]);
                if (empty($org)) return $value;
                if ($portfolio) {
                    return $org['name'];
                }
                return '<a href="' . ROOTPATH . '/organizations/view/' . $org['_id'] . '">' . $org['name'] . '</a>';
            default:
                if (is_string($value)) {
                    return $value;
                }
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        }
    }

    public function getCollaborators()
    {
        $collaborators = [];
        if (empty($this->project['collaborators'] ?? [])) {
            return $collaborators;
        }

        foreach ($this->project['collaborators'] as $collab) {
            if (isset($collab['organization']) && is_array($collab['organization'])) {
                $collab['organization'] = $collab['organization']['_id'];
            }
            $org_id = $collab['organization'];
            $org = $this->db->organizations->findOne(['_id' => $org_id]);
            if (empty($org)) continue;
            $collaborators[] = [
                'id' => strval($org['_id']),
                'name' => $org['name'],
                'type' => $org['type'] ?? 'Other',
                'role' => $collab['role'] ?? 'partner',
                'icon' => Project::getCollaboratorIcon($org['type'] ?? 'Other'),
                'lat' => $org['lat'] ?? null,
                'lng' => $org['lng'] ?? null,
                'country' => $org['country'] ?? null,
                'location' => $org['location'] ?? null,
            ];
        }
        return $collaborators;
    }

    public function getFieldsLegacy($type)
    {
        return 'NO LONGER SUPPORTED';
    }
    public function setProject($project)
    {
        $this->project = $project;
    }
    public function setProjectById($project_id)
    {
        $this->project = $this->db->projects->findOne(['_id' => DB::to_ObjectID($project_id)]);
    }

    public function getStatus($status = '')
    {
        switch ($this->project['status'] ?? $status) {
            case 'preparation':
                return "<span class='badge muted'>" . lang('in preparation', 'in Vorbereitung') . "</span>";
            case 'applied':
            case 'proposed':
                return "<span class='badge signal'>" . lang('proposed', 'beantragt') . "</span>";
            case 'review':
                return "<span class='badge warning'>" . lang('under review', 'in Begutachtung') . "</span>";
            case 'approved':
            case 'accepted':
                if ($this->inPast())
                    return "<span class='badge success'>" . lang('ended', 'beendet') . "</span>";
                return "<span class='badge success'>" . lang('approved', 'bewilligt') . "</span>";
            case 'rejected':
                return "<span class='badge danger'>" . lang('rejected', 'abgelehnt') . "</span>";
            case 'finished':
                return "<span class='badge success'>" . lang('finished', 'abgeschlossen') . "</span>";
            case 'withdrawn':
                return "<span class='badge muted'>" . lang('withdrawn', 'zurückgezogen') . "</span>";
            case 'project':
                if ($this->inPast())
                    return "<span class='badge dark'>" . lang('ended', 'finished') . "</span>";
                return "<span class='badge primary'>" . lang('ongoing', 'laufend') . "</span>";
            default:
                return "<span class='badge'>" . lang('unknown', 'unbekannt') . "</span>";
        }
    }

    public function getType($cls = '', $default = 'third-party')
    {
        $type = $this->project['type'] ?? $default;
        $project_type = $this->getProjectType($type);
        if (!empty($project_type)) {
            $style = "style='background-color: " . $project_type['color'] . "33; color: " . $project_type['color'] . "'";
            $return = "<span class='badge no-wrap $cls' $style>";
            if (isset($project_type['icon'])) {
                $return .= '<i class="ph ph-' . $project_type['icon'] . '"></i> ';
            }
            $return .= lang($project_type['name'], $project_type['name_de'] ?? null) . "</span>";
            return $return;
        }

        // LEGACY SUPPORT
        if ($type == 'Drittmittel') { ?>
            <span class="badge text-danger no-wrap <?= $cls ?>">
                <i class="ph ph-hand-coins"></i>
                <?= lang('Third-party funded', 'Drittmittel') ?>
            </span>

        <?php } elseif ($type == 'Stipendium') { ?>
            <span class="badge text-success no-wrap <?= $cls ?>">
                <i class="ph ph-tip-jar"></i>
                <?= lang('Stipendiate', 'Stipendium') ?>
            </span>
        <?php } else if ($type == 'Eigenfinanziert') { ?>
            <span class="badge text-signal no-wrap <?= $cls ?>">
                <i class="ph ph-piggy-bank"></i>
                <?= lang('Self-funded', 'Eigenfinanziert') ?>
            </span>
        <?php } else if ($type == 'Teilprojekt') { ?>
            <span class="badge text-danger no-wrap <?= $cls ?>">
                <i class="ph ph-hand-coins"></i>
                <?= lang('Subproject', 'Teilprojekt') ?>
            </span>
        <?php } else { ?>
            <span class="badge text-muted no-wrap <?= $cls ?>">
                <i class="ph ph-coin"></i>
                <?= lang('Other', 'Sonstiges') ?>
            </span>
<?php }
    }

    public function getRoleRaw()
    {
        $role = $this->project['role'] ?? 'associated';
        return $this->getValue('project-institute-role', $role);
    }

    public function getRole()
    {
        $label = $this->getRoleRaw();
        if (($this->project['role'] ?? '') == 'coordinator') {
            return "<span class='badge no-wrap'>" . '<i class="ph ph-crown text-signal"></i> ' . $label . "</span>";
        }
        if (($this->project['role'] ?? '') == 'associated') {
            return "<span class='badge no-wrap'>" . '<i class="ph ph-address-book text-muted"></i> ' . $label . "</span>";
        }
        return "<span class='badge no-wrap'>" . '<i class="ph ph-handshake text-muted"></i> ' . $label . "</span>";
    }

    public static function getCollaboratorIcon($collab, $cls = "")
    {
        switch ($collab) {
            case 'Education':
                return '<i class="ph ' . $cls . ' ph-graduation-cap"></i>';
            case 'Healthcare':
                return '<i class="ph ' . $cls . ' ph-heartbeat"></i>';
            case 'Company':
                return '<i class="ph ' . $cls . ' ph-buildings"></i>';
            case 'Archive':
                return '<i class="ph ' . $cls . ' ph-archive"></i>';
            case 'Nonprofit':
                return '<i class="ph ' . $cls . ' ph-hand-coins"></i>';
            case 'Government':
                return '<i class="ph ' . $cls . ' ph-bank"></i>';
            case 'Facility':
                return '<i class="ph ' . $cls . ' ph-warehouse"></i>';
            case 'Other':
                return '<i class="ph ' . $cls . ' ph-house"></i>';
            default:
                return '<i class="ph ' . $cls . ' ph-house"></i>';
        }
    }

    public function getFunder()
    {
        $funder = $this->project['funder'] ?? 'others';
        return $this->getValue('funder', $funder);
    }
    public function getFundingType()
    {
        $funder = $this->project['funding_type'] ?? 'others';
        return $this->getValue('funding-type', $funder);
    }

    public function isNagoyaRelevant()
    {
        $nagoya = $this->project['nagoya'] ?? [];
        return ($nagoya['enabled'] ?? false);
    }

    public function getCountryRole($role)
    {
        $country_roles = [
            'in' => lang('Research in', 'Forschung in'),
            'about' => lang('Research about', 'Forschung über'),
            'both' => lang('Research in and about', 'Forschung in und über')
        ];
        return $country_roles[$role] ?? $role;
    }

    public function getPurpose()
    {
        $purpose = $this->project['purpose'] ?? 'others';
        return $this->getValue('project-purpose', $purpose);
    }
    function getFundingNumbers($seperator)
    {
        if (!isset($this->project['funding_number']) || empty($this->project['funding_number']))
            return '-';
        if (is_string($this->project['funding_number']) || is_numeric($this->project['funding_number']))
            return $this->project['funding_number'];
        if (is_array($this->project['funding_number'])) {
            return implode($seperator, $this->project['funding_number']);
        }
        return implode($seperator, DB::doc2Arr($this->project['funding_number']));
    }

    /**
     * Get date range as string, e.g. "01/2020 - 12/2021". If end date is empty, return "01/2020 - unknown".
     *
     * @return string Date range.
     */
    public function getDateRange()
    {
        $start = $this->getStartDate();
        $end = $this->getEndDate();
        return "$start - $end";
    }

    function inPast()
    {
        if (!isset($this->project['end']) && isset($this->project['end_date'])){
                // ISO date format
                $end = new DateTime($this->project['end_date']);
        } else {
            if (!isset($this->project['end']) || !isset($this->project['end']['year'])) {
                // no end date set, so project is probably ongoing
                return false;
            }
            $end = new DateTime();
            $end->setDate(
                $this->project['end']['year'],
                $this->project['end']['month'] ?? 1,
                $this->project['end']['day'] ?? 1
            );
        }
        $today = new DateTime();
        if ($end < $today) return true;
        return false;
    }

    public function getStartDate()
    {
        if (!isset($this->project['start']) && isset($this->project['start_proposed'])) {
            // start proposed is in ISO
            return Document::format_date($this->project['start_proposed']);
        }

        return sprintf('%02d', $this->project['start']['month']) . "/" . $this->project['start']['year'];
    }
    public function getEndDate()
    {
        if (!isset($this->project['end']) && isset($this->project['end_proposed'])) {
            // end proposed is in ISO
            return Document::format_date($this->project['end_proposed']);
        }
        if (!isset($this->project['end']) || !isset($this->project['end']['year'])) {
            // no end date set
            return lang('unknown', 'unbekannt');
        }
        return sprintf('%02d', $this->project['end']['month']) . "/" . $this->project['end']['year'];
    }
    public function getDuration()
    {
        if (!isset($this->project['start_date']) || !isset($this->project['end_date']))
            return '-';

        $start = $this->project['start_date']; // in format yyyy-mm-dd
        $end = $this->project['end_date']; // in format yyyy-mm-dd

        // get number of month between start and end
        $start = new DateTime($start);
        $end = new DateTime($end);
        $interval = $start->diff($end);
        $years = $interval->y;
        $months = $interval->m;

        $total_month = $years * 12 + $months + 1;
        return $total_month;
    }
    public function getProgress()
    {
        $end = new DateTime();
        $end->setDate(
            $this->project['end']['year'],
            $this->project['end']['month'] ?? 1,
            $this->project['end']['day'] ?? 1
        );
        $start = new DateTime();
        $start->setDate(
            $this->project['start']['year'],
            $this->project['start']['month'] ?? 1,
            $this->project['start']['day'] ?? 1
        );
        $today = new DateTime();
        $progress = 0;
        if ($end <= $today) {
            $progress = 100;
        } else {
            $progress = $start->diff($today)->days / $start->diff($end)->days * 100;
        }
        return round($progress);
    }

    public function personRoleRaw($role)
    {
        return $this->getValuesByKey('project-person-role', $role);
    }

    public function personRole($role)
    {
        return $this->getValue('project-person-role', $role);
    }

    public function getProjectStatus()
    {
        if ($this->inPast()) {
            return '<i class="ph ph-check-circle text-success"></i> ' . lang('ended', 'abgeschlossen');
        } else {
            return '<i class="ph ph-play-circle text-signal"></i> ' . lang('ongoing', 'laufend');
        }
    }

    public function getTimeline()
    {
        $startDate = $this->project['start_date']; // ISO date string
        $endDate = $this->project['end_date']; // ISO date string
        $today = strtotime(date('Y-m-d'));
        if ($startDate === null || $endDate === null) {
            return 'unknown';
        }
        $startTimestamp = strtotime($startDate);
        $endTimestamp = strtotime($endDate);
        if ($startTimestamp > $today) {
            return 'future';
        }
        // check if end is in the past
        if ($endTimestamp < $today) {
            return 'past';
        }
        return 'ongoing';
    }

    public function widgetSmall()
    {
        $widget = '<a class="module" href="' . ROOTPATH . '/projects/view/' . $this->project['_id'] . '">';
        $widget .= '<span class="float-right">' . $this->getProjectStatus() . '</span>';
        $widget .= '<h5 class="m-0">' . $this->project['name'] . '</h5>';
        $widget .= '<small class="d-block text-muted mb-5">' . $this->project['title'] . '</small>';
        if (isset($this->project['funder']))
            $widget .= '<span class="float-right text-muted">' . $this->project['funder'] . '</span>';
        $widget .= '<span class="text-muted">' . $this->getDateRange() . '</span>';
        $widget .= '</a>';
        return $widget;
    }

    public function widgetSubproject()
    {
        $contacts = array_column(DB::doc2Arr($this->project['persons']), 'name');
        $widget = '<a class="module" href="' . ROOTPATH . '/projects/view/' . $this->project['_id'] . '">';
        $widget .= '<h5 class="m-0">' . $this->project['name'] . '</h5>';
        $widget .= '<small class="d-block text-muted mb-5">' . $this->project['title'] . '</small>';
        // contact
        if (!empty($contacts)) {
            $widget .= '<span class=" text-muted">';
            $widget .= '<i class="ph ph-user"></i> ' . implode(', ', $contacts) . ' ';
            $widget .= '</span>';
        }
        $widget .= '</a>';
        return $widget;
    }

    public function widgetPortal($cls = "module")
    {
        $widget = '<a class="' . $cls . '" href="' . $base . '/project/' . $this->project['_id'] . '">';
        $widget .= '<span class="float-right">' . $this->getProjectStatus() . '</span>';
        $widget .= '<h5 class="m-0">' . $this->project['name'] . '</h5>';
        $widget .= '<p class="d-block text-muted">' . $this->project['title'] . '</p>';
        if (isset($this->project['funder']))
            $widget .= '<span class="float-right text-muted">' . $this->project['funder'] . '</span>';
        $widget .= '<span class="text-muted">' . $this->getDateRange() . '</span>';
        $widget .= '</a>';
        return $widget;
    }


    public function widgetLarge($user = null, $external = false, $collection = 'projects')
    {
        $widget = '<a class="module" href="' . ROOTPATH . '/' . $collection . '/view/' . $this->project['_id'] . '" ' . ($external ? 'target="_blank"' : '') . '>';
        $widget .= '<span class="float-right">' . $this->getDateRange() . '</span>';
        $widget .= '<h5 class="m-0">' . $this->project['name'] . '</h5>';
        $widget .= '<small class="d-block text-muted mb-5">' . $this->project['title'] . '</small>';

        if ($user === null)
            $widget .= '<span class="float-right">' . $this->getRole() . '</span> ';
        else {
            $userrole = '';
            foreach ($this->project['persons'] as $p) {
                if ($p['user'] == $user) {
                    $userrole = $p['role'];
                    break;
                }
            }
            $widget .= '<span class="float-right badge">' . $this->personRole($userrole) . '</span> ';
        }
        if ($this->project['status'] != 'project') {
            $widget .= '<span class="mr-10">' . $this->getStatus() . '</span> ';
        }
        if (isset($this->project['funder']))
            $widget .= '<span class="text-muted">' . $this->project['funder'] . '</span>';
        $widget .= '</a>';
        return $widget;
    }

    public function getScope($collaborators = [])
    {
        $req = $this->db->adminGeneral->findOne(['key' => 'affiliation']);
        $institute = DB::doc2Arr($req['value']);
        $countries = [];
        if (!empty($collaborators) && isset($collaborators[0]) && isset($collaborators[0]['country'])) {
            $countries = array_column($collaborators, 'country');
        } else {
            $collaborators = $this->getCollaborators();
            $countries = array_column($collaborators, 'country');
        }

        if (!empty($institute['country'] ?? null)) {
            $countries[] = $institute['country'];
        }

        if (empty($countries)) return ['scope' => 'local', 'region' => '-'];

        $countries = array_unique(array_map('strtoupper', array_filter($countries)));
        if (count($countries) == 1) return ['scope' => 'national', 'region' => $this->getCountry($countries[0], 'name')];

        $continents = [];
        foreach ($countries as $code) {
            $continents[] = $this->getCountry($code, 'continent');
        }
        $continents = array_unique($continents);
        if (count($continents) == 1) return ['scope' => 'continental', 'region' => $continents[0]];

        return ['scope' => 'international', 'region' => 'world'];
    }

    public function getContinents()
    {
        $collaborators = DB::doc2Arr($this->project['collaborators'] ?? []);
        $countries = array_column($collaborators, 'country');
        $countries = array_unique($countries);
        $continents = [];
        foreach ($countries as $code) {
            $continents[] = $this->getCountry($code, 'continent');
        }
        $continents = array_unique($continents);
        return $continents;
    }
    public function getUnits($depts_only = false)
    {
        // get units based on project persons
        $units = [];
        $Groups = new Groups();

        $start = $this->project['start_date'];
        foreach ($this->project['persons'] as $person) {
            $u = DB::doc2Arr($person['units'] ?? []);
            if (empty($u)) {
                $u = $Groups->getPersonUnit($person['user'], $start);
                if (empty($u)) continue;
                $u = array_column($u, 'unit');
            }

            if (!empty($u)) {
                $units = array_merge($units, $u);
            }
        }
        if (!$depts_only) return $units;
        return $Groups->deptHierarchies($units);
    }


    /**
     * Function to convert array into human readable Module fields
     */
    private function convertProject4humans($doc)
    {

        $omit_fields = ['_id', 'history', 'comment', 'files', 'activities', 'updated_by', 'updated', 'start_date', 'teaser', 'teaser_en', 'end_date'];

        $result = [];

        foreach ($doc as $key => $val) {
            if (in_array($key, $omit_fields)) continue;
            $val = $this->printField($key, $val);
            if ($val instanceof BSONArray || $val instanceof BSONDocument) {
                $val = DB::doc2Arr($val);
            }
            if (is_array($val)) {
                if (is_string($val[0])) {
                    $val = implode(', ', $val);
                } else {
                    $val = json_encode($val);
                }
            }
            // list items (e.g. applicants) would otherwise run together without a separator
            $val = preg_replace('#</li>\s*<li[^>]*>#', ', ', strval($val));
            $val = strip_tags($val);
            $result[$key] = $val;
        }
        return $result;
    }

    /**
     * function to add update history in a document
     */
    public function updateHistory($new_doc, $id, $collection = 'projects')
    {
        if (DB::is_ObjectID($id)) {
            $id = $this->to_ObjectID($id);
        }
        $old_doc = $this->db->$collection->findOne(['_id' => $id]);
        $hist = [
            'date' => date('Y-m-d'),
            'user' => $_SESSION['username'] ?? 'system',
            'type' => 'edited',
            // 'current' => 'unchanged'
            'changes' => []
        ];
        $new_ = $this->convertProject4humans($new_doc);
        $old_ = $this->convertProject4humans($old_doc);
        $diff = array_diff_assoc($new_, $old_);

        if (!empty($diff)) {
            $changes = [];
            foreach ($diff as $key => $val) {
                $changes[$key] = ['before' => $old_[$key] ?? null, 'after' => $val];
            }
            $hist['changes'] = $changes;
        }
        // dump($hist, true);
        // die;
        $new_doc['history'] = $old_doc['history'] ?? [];
        $new_doc['history'][] = $hist;
        return $new_doc;
    }
}
