<?php

namespace ProcessWire;

/**
 * Embargo — keeps pages that carry an `embargo_date` unpublished until that date
 * and releases them automatically once it has been reached.
 *
 * Guard: every save (normal saves and field-only saves) of a page whose template
 * has the field is checked. A page with a future date is switched to unpublished
 * instead of blocking the save, so the state is always unambiguous. A lazy cron
 * job releases pages whose date has been reached.
 *
 * @property int $enabled      Master switch (default on)
 * @property string $interval  LazyCron interval hook name (default everyHour)
 * @property int $clearProCache  Clear the full ProCache after a release (default off)
 */
class Embargo extends WireData implements Module, ConfigurableModule, CliModule
{
    const FIELD = 'embargo_date';

    /** LazyCron interval hooks; must match LazyCron::timeFuncs. */
    const INTERVALS = [
        'everyMinute',
        'every2Minutes',
        'every3Minutes',
        'every4Minutes',
        'every5Minutes',
        'every10Minutes',
        'every15Minutes',
        'every30Minutes',
        'every45Minutes',
        'everyHour',
        'every2Hours',
        'every4Hours',
        'every6Hours',
        'every12Hours',
        'everyDay',
        'every2Days',
        'every4Days',
        'everyWeek',
        'every2Weeks',
        'every4Weeks',
    ];

    const MAX_PER_RUN = 100;
    const MAX_RUN_SECONDS = 20;

    /** @var bool Skip all guard checks (migrations, imports, emergencies). */
    protected $bypass = false;

    /** @var array<int,bool> Page IDs whose field-only save needs a status fix. */
    protected $pendingFieldSave = [];

    public static function getModuleInfo()
    {
        return [
            'title' => 'Embargo',
            'version' => '0.1.0',
            'summary' => 'Blocks publishing of pages until their embargo_date and releases them automatically.',
            'author' => 'webmanufaktur',
            'icon' => 'calendar',
            'autoload' => true,
            'singular' => true,
            'requires' => 'ProcessWire>=3.0.260, LazyCron',
            'cli' => 'embargo',
        ];
    }

    public function __construct()
    {
        parent::__construct();
        $this->setArray(self::defaults());
    }

    public static function defaults(): array
    {
        return [
            'enabled' => 1,
            'interval' => 'everyHour',
            'clearProCache' => 0,
        ];
    }

    public function init()
    {
        if (!$this->enabled) {
            return;
        }

        $interval = in_array($this->interval, self::INTERVALS, true) ? $this->interval : 'everyHour';
        $this->addHookAfter('LazyCron::' . $interval, $this, 'hookCron');
    }

    public function ready()
    {
        if (!$this->enabled) {
            return;
        }

        $this->addHookBefore('Pages::saveReady', $this, 'guardSaveReady');
        $this->addHookBefore('Pages::saveFieldReady', $this, 'guardSaveFieldReady');
        $this->addHookAfter('Pages::savedField', $this, 'guardSavedField');
        $this->addHookAfter('ProcessPageEdit::buildForm', $this, 'hookPageEditForm');
    }

    /* ------------------------------------------------------------------ Public API */

    /** Enable/disable the guard for the current request (migrations, imports). */
    public function setBypass(bool $bypass = true): void
    {
        $this->bypass = $bypass;
    }

    public function isBypassed(): bool
    {
        return $this->bypass;
    }

    /** Release all pages whose embargo date has been reached. Returns the count. */
    public function runCron(): int
    {
        if (!$this->enabled) {
            return 0;
        }

        $pages = $this->wire('pages');
        $until = strtotime('today') + 86399;
        $selector = self::FIELD . '>0, ' . self::FIELD . '<=' . $until
            . ', include=all, status=' . Page::statusUnpublished . ', status!=hidden'
            . ', limit=' . self::MAX_PER_RUN;

        $released = 0;
        $failed = 0;
        $started = microtime(true);

        foreach ($pages->find($selector) as $page) {
            if (microtime(true) - $started > self::MAX_RUN_SECONDS) {
                $this->logLine('cron time budget reached, remaining pages deferred to the next run');
                break;
            }
            // Hidden pages stay as they are (deliberately not released), trash is ignored.
            if ($page->hasStatus(Page::statusHidden) || $page->hasStatus(Page::statusTrash)) {
                continue;
            }
            // Drafts (ProDrafts) remain out of scope; the page itself is not the draft.
            if ($page->hasStatus(Page::statusDraft)) {
                continue;
            }
            try {
                $page->of(false);
                $page->removeStatus(Page::statusUnpublished);
                $pages->save($page);
                $released++;
                $this->logLine(sprintf(
                    'released page %d %s (embargo_date %s)',
                    $page->id,
                    $page->path,
                    date('Y-m-d', (int) $page->getUnformatted(self::FIELD))
                ));
            } catch (\Throwable $e) {
                $failed++;
                $this->logLine(sprintf('release failed for page %d: %s', $page->id, $e->getMessage()));
            }
        }

        if ($released && $this->clearProCache) {
            $this->clearProCache();
        }

        if ($released || $failed) {
            $this->logLine(sprintf('cron run: released %d page(s), %d failure(s)', $released, $failed));
        }
        $this->wire('cache')->save('Embargo.lastRun', time(), WireCache::expireNever);

        return $released;
    }

    /* ------------------------------------------------------------------ Guard */

    public function guardSaveReady(HookEvent $event): void
    {
        if ($this->bypass) {
            return;
        }
        $page = $event->arguments(0);
        if ($page instanceof Page) {
            $this->enforce($page);
        }
    }

    public function guardSaveFieldReady(HookEvent $event): void
    {
        if ($this->bypass) {
            return;
        }
        $page = $event->arguments(0);
        if (!$page instanceof Page || !$this->isEmbargoed($page)) {
            return;
        }
        // The status cannot be persisted by saveField(), so remember the page and
        // correct it right after the field has been saved.
        $this->pendingFieldSave[$page->id] = true;
    }

    public function guardSavedField(HookEvent $event): void
    {
        $page = $event->arguments(0);
        if (!$page instanceof Page || !isset($this->pendingFieldSave[$page->id])) {
            return;
        }
        unset($this->pendingFieldSave[$page->id]);

        if (!$this->enforce($page)) {
            return;
        }

        try {
            $this->wire('pages')->save($page);
        } catch (\Throwable $e) {
            $this->logLine(sprintf('status fix after saveField failed for page %d: %s', $page->id, $e->getMessage()));
        }
    }

    /**
     * Should this page be locked? Checks field, date and status.
     */
    protected function isEmbargoed(Page $page): bool
    {
        if (!$page->id) {
            return false;
        }
        $template = $page->template;
        if (!$template || !$template->hasField(self::FIELD)) {
            return false;
        }
        if ($page->hasStatus(Page::statusTrash) || $page->hasStatus(Page::statusDeleted)) {
            return false;
        }
        if ($page->hasStatus(Page::statusDraft)) {
            return false;
        }
        // Never trust the formatted value: FieldtypeDatetime returns a string there.
        $ts = (int) $page->getUnformatted(self::FIELD);
        if ($ts <= 0) {
            return false;
        }
        if ($ts <= strtotime('today')) {
            return false;
        }
        if ($page->hasStatus(Page::statusUnpublished)) {
            return false;
        }

        return true;
    }

    /** Locks the page if needed. Returns true when the status was changed. */
    protected function enforce(Page $page): bool
    {
        if (!$this->isEmbargoed($page)) {
            return false;
        }

        $ts = (int) $page->getUnformatted(self::FIELD);
        $page->addStatus(Page::statusUnpublished);
        $this->notifyLocked($page, $ts);

        return true;
    }

    protected function notifyLocked(Page $page, int $ts): void
    {
        $this->logLine(sprintf(
            'locked page %d %s until %s',
            $page->id,
            $page->path,
            date('Y-m-d', $ts)
        ));

        $process = $this->wire('process');
        if ($process instanceof \ProcessWire\ProcessPageEdit && $this->wire('user')->isLoggedin()) {
            // ProcessPageEdit redirects after save, so a normal notice would be lost.
            $this->wire('session')->warning(sprintf(
                $this->_('Embargo: saved, but the page stays unpublished until %s.'),
                date('d.m.Y', $ts)
            ));
        }
    }

    /** Inline hint in the page edit form, directly below the date field. */
    public function hookPageEditForm(HookEvent $event): void
    {
        $page = $event->object->getPage();
        if (!$page instanceof Page || !$page->template || !$page->template->hasField(self::FIELD)) {
            return;
        }

        $form = $event->return;
        $anchor = $form->getChildByName(self::FIELD);
        if (!$anchor) {
            return;
        }

        $ts = (int) $page->getUnformatted(self::FIELD);
        if ($ts <= 0) {
            return;
        }

        if ($ts > strtotime('today')) {
            $text = sprintf(
                $this->_('🔒 Embargo active: the page stays unpublished until %s. Automatic release on %s.'),
                date('d.m.Y', strtotime('-1 day', $ts)),
                date('d.m.Y', $ts)
            );
        } else {
            $text = sprintf(
                $this->_('✔ Embargo expired since %s — publishing is allowed (the cron may have released it already).'),
                date('d.m.Y', $ts)
            );
        }

        /** @var InputfieldMarkup $markup */
        $markup = $this->wire('modules')->get('InputfieldMarkup');
        $markup->name = 'embargo_hint';
        $markup->label = $this->_('Embargo');
        $markup->icon = 'lock';
        $markup->value = '<p class="detail">' . $this->wire('sanitizer')->entities($text) . '</p>';
        $markup->collapsed = Inputfield::collapsedNo;
        $parent = $anchor->getParent();
        if ($parent) {
            $parent->insertAfter($markup, $anchor);
        } else {
            $form->insertAfter($markup, $anchor);
        }
    }

    /* ------------------------------------------------------------------ LazyCron / CLI */

    public function hookCron(HookEvent $event): void
    {
        $this->runCron();
    }

    public function executeCli(array $args)
    {
        $released = $this->runCron();
        echo sprintf($this->_('Embargo cron: released %d page(s).'), $released);
    }

    public function getCliCommands()
    {
        return [
            'run' => 'Release all pages whose embargo date has been reached',
        ];
    }

    /* ------------------------------------------------------------------ Field / install */

    public function ___install()
    {
        $this->ensureField();
        $config = array_merge(self::defaults(), (array) $this->wire('modules')->getConfig($this));
        $this->wire('modules')->saveConfig($this, $config);
        $this->logLine('module installed (field ' . (wire('fields')->get(self::FIELD) ? 'present' : 'missing') . ')');
    }

    public function ___upgrade($fromVersion, $toVersion)
    {
        $this->ensureField();
    }

    protected function ensureField(): void
    {
        $fields = $this->wire('fields');
        if ($fields->get(self::FIELD)) {
            return;
        }

        $field = new Field();
        $field->type = $this->wire('modules')->get('FieldtypeDatetime');
        $field->name = self::FIELD;
        $field->label = $this->_('Embargo date');
        $field->description = $this->_('The page cannot be published before this date. It is released automatically on that day.');
        $field->set('dateInputFormat', 'Y-m-d');
        $field->set('dateOutputFormat', 'd.m.Y');
        $field->set('timeInputFormat', '');
        $field->set('inputType', 'html');
        $field->save();
    }

    /* ------------------------------------------------------------------ Settings */

    public function getModuleConfigInputfields(array $data)
    {
        $modules = $this->wire('modules');
        $wrapper = $this->wire(new InputfieldWrapper());
        $data = array_merge(self::defaults(), $data);

        /** @var InputfieldCheckbox $field */
        $field = $modules->get('InputfieldCheckbox');
        $field->name = 'enabled';
        $field->label = $this->_('Enabled');
        $field->checked = !empty($data['enabled']);
        $field->description = $this->_('Main switch: disables the guard and the cron job.');
        $wrapper->append($field);

        /** @var InputfieldSelect $field */
        $field = $modules->get('InputfieldSelect');
        $field->name = 'interval';
        $field->label = $this->_('Cron interval');
        $field->description = $this->_('How often LazyCron should check for pages that are due. LazyCron only runs on web requests; use `php index.php embargo run` for a manual run.');
        foreach (self::INTERVALS as $interval) {
            $field->addOption($interval, $interval);
        }
        $field->value = in_array($data['interval'] ?? '', self::INTERVALS, true) ? $data['interval'] : 'everyHour';
        $wrapper->append($field);

        /** @var InputfieldCheckbox $field */
        $field = $modules->get('InputfieldCheckbox');
        $field->name = 'clearProCache';
        $field->label = $this->_('Clear ProCache completely after a release');
        $field->checked = !empty($data['clearProCache']);
        $field->description = $this->_('Normally not needed: the page save triggers the regular ProCache hooks. Use as an emergency exit only.');
        $wrapper->append($field);

        $wrapper->append($this->statusInputfield());

        return $wrapper;
    }

    protected function statusInputfield(): Inputfield
    {
        $sanitizer = $this->wire('sanitizer');
        $fields = $this->wire('fields');
        $lines = [];

        $field = $fields->get(self::FIELD);
        $lines[] = $field
            ? $this->_('Field present: yes') . ' (' . $sanitizer->entities($field->type->name) . ')'
            : '<strong>' . $this->_('Field present: no') . '</strong>';

        $templates = [];
        foreach ($this->wire('templates') as $template) {
            if ($template->flags & Template::flagSystem) {
                continue;
            }
            if ($template->hasField(self::FIELD)) {
                $templates[] = $template->name;
            }
        }
        $lines[] = $templates
            ? $this->_('Attached to templates:') . ' ' . $sanitizer->entities(implode(', ', $templates))
            : '<strong>' . $this->_('Attached to no template') . '</strong> — '
                . $this->_('the guard has no effect until the field is added to a template.');

        $lastRun = (int) $this->wire('cache')->get('Embargo.lastRun');
        $lines[] = $lastRun
            ? $this->_('Last cron run:') . ' ' . date('d.m.Y H:i', $lastRun)
            : $this->_('The cron has not run yet.');

        $logFile = rtrim((string) $this->wire('config')->paths->logs, '/') . '/embargo.txt';
        if (is_file($logFile)) {
            $all = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            $tail = array_slice($all, -5);
            if ($tail) {
                $lines[] = $this->_('Last log lines:') . '<br><code>'
                    . implode('<br>', array_map([$sanitizer, 'entities'], $tail)) . '</code>';
            }
        }

        /** @var InputfieldMarkup $markup */
        $markup = $this->wire('modules')->get('InputfieldMarkup');
        $markup->name = 'embargo_status';
        $markup->label = $this->_('Status');
        $markup->value = '<p>' . implode('</p><p>', $lines) . '</p>';

        return $markup;
    }

    /* ------------------------------------------------------------------ Helpers */

    protected function logLine(string $message): void
    {
        $this->wire('log')->save('embargo', $message);
    }

    protected function clearProCache(): void
    {
        $procache = $this->wire('modules')->get('ProCache');
        if ($procache && is_callable([$procache, 'clearAll'])) {
            $procache->clearAll();
            $this->logLine('ProCache cleared');
        }
    }
}
