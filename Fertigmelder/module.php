<?php

declare(strict_types=1);

/**
 * Fertigmelder für IP-Symcon
 *
 * Erkennt anhand der Leistungsaufnahme (HomeMatic HM-ES-PMSw1-Pl, HomeMatic IP HmIP-PSM/-BSM/-FSM
 * oder jede andere Leistungsvariable) Start und Ende von Haushaltsgeräten wie Waschmaschine,
 * Trockner oder Spülmaschine und meldet das Programmende per Alexa-Sprachausgabe
 * (Modul "Echo Remote") mit frei einstellbaren Echo-Geräten und Lautstärken.
 */
class Fertigmelder extends IPSModule
{
    // Gerätestatus
    private const STATE_OFF = 0;
    private const STATE_READY = 1;
    private const STATE_RUNNING = 2;
    private const STATE_FINISHED = 3;

    // Modul-GUIDs
    private const ECHO_MODULE_ID = '{496AB8B5-396A-40E4-AF41-32F4C48AC90D}';
    private const HM_DEVICE_MODULE_ID = '{EE4A81C6-5C90-4DB7-AD2F-F6BBD521412E}';

    // Instanzstatus
    private const STATUS_INVALID_POWER_VARIABLE = 201;
    private const STATUS_INVALID_SPEAKER = 202;

    private const CHECK_INTERVAL_MS = 15000;
    private const MAX_INTEGRATION_GAP = 900; // Sekunden: größere Lücken (z. B. Neustart) nicht hochrechnen
    private const HISTORY_SIZE = 5;

    /**
     * Vorlagen je Gerätetyp. Werte sind praxiserprobte Startpunkte und lassen sich im Formular anpassen.
     */
    private const PRESETS = [
        1 => ['ApplianceName' => 'Waschmaschine', 'StartThreshold' => 15.0, 'StartDelay' => 60, 'StopThreshold' => 4.0, 'StopDelay' => 300, 'MinRunTime' => 10, 'SpikeTolerance' => 30, 'OffThreshold' => 0.5, 'TextFinished' => 'Die Waschmaschine ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Die Waschmaschine ist seit {seit} fertig.'],
        2 => ['ApplianceName' => 'Trockner', 'StartThreshold' => 100.0, 'StartDelay' => 60, 'StopThreshold' => 20.0, 'StopDelay' => 180, 'MinRunTime' => 10, 'SpikeTolerance' => 60, 'OffThreshold' => 0.5, 'TextFinished' => 'Der Trockner ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Der Trockner ist seit {seit} fertig.'],
        3 => ['ApplianceName' => 'Wärmepumpentrockner', 'StartThreshold' => 50.0, 'StartDelay' => 60, 'StopThreshold' => 10.0, 'StopDelay' => 240, 'MinRunTime' => 15, 'SpikeTolerance' => 60, 'OffThreshold' => 0.5, 'TextFinished' => 'Der Trockner ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Der Trockner ist seit {seit} fertig.'],
        4 => ['ApplianceName' => 'Spülmaschine', 'StartThreshold' => 15.0, 'StartDelay' => 60, 'StopThreshold' => 3.0, 'StopDelay' => 600, 'MinRunTime' => 20, 'SpikeTolerance' => 30, 'OffThreshold' => 0.5, 'TextFinished' => 'Die Spülmaschine ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Die Spülmaschine ist seit {seit} fertig.'],
        5 => ['ApplianceName' => 'Kaffeemaschine', 'StartThreshold' => 500.0, 'StartDelay' => 5, 'StopThreshold' => 20.0, 'StopDelay' => 60, 'MinRunTime' => 1, 'SpikeTolerance' => 10, 'OffThreshold' => 0.5, 'TextFinished' => 'Der Kaffee ist fertig.', 'TextRepeat' => 'Erinnerung: Der Kaffee ist seit {seit} fertig.'],
    ];

    public function Create()
    {
        parent::Create();

        // Allgemein
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyInteger('DeviceType', 1);
        $this->RegisterPropertyString('ApplianceName', 'Waschmaschine');

        // Messung
        $this->RegisterPropertyInteger('HMInstanceID', 0);
        $this->RegisterPropertyInteger('PowerVariableID', 0);
        $this->RegisterPropertyInteger('EnergyVariableID', 0);
        $this->RegisterPropertyInteger('EnergyUnit', 0); // 0 = Wh, 1 = kWh
        $this->RegisterPropertyInteger('SwitchVariableID', 0);

        // Erkennung
        $this->RegisterPropertyFloat('StartThreshold', 15.0);
        $this->RegisterPropertyInteger('StartDelay', 60);
        $this->RegisterPropertyFloat('StopThreshold', 4.0);
        $this->RegisterPropertyInteger('StopDelay', 300);
        $this->RegisterPropertyInteger('MinRunTime', 10);
        $this->RegisterPropertyInteger('SpikeTolerance', 30);
        $this->RegisterPropertyFloat('OffThreshold', 0.5);

        // Ansage
        $this->RegisterPropertyString('Speakers', '[]');
        $this->RegisterPropertyInteger('AnnouncementMode', 0); // 0 = Sprachausgabe, 1 = Ankündigung (Gong)
        $this->RegisterPropertyBoolean('RestoreVolume', true);
        $this->RegisterPropertyString('TextFinished', 'Die Waschmaschine ist fertig. Laufzeit {dauer}.');
        $this->RegisterPropertyString('TextStart', '');
        $this->RegisterPropertyString('TextRepeat', 'Erinnerung: Die Waschmaschine ist seit {seit} fertig.');

        // Erinnerung
        $this->RegisterPropertyInteger('RepeatInterval', 0);
        $this->RegisterPropertyInteger('RepeatMax', 3);

        // Ruhezeit
        $this->RegisterPropertyBoolean('QuietEnabled', false);
        $this->RegisterPropertyString('QuietStart', '{"hour":22,"minute":0,"second":0}');
        $this->RegisterPropertyString('QuietEnd', '{"hour":7,"minute":0,"second":0}');
        $this->RegisterPropertyInteger('QuietMode', 1); // 0 = verwerfen, 1 = nach Ruhezeit nachholen

        // Erweitert
        $this->RegisterPropertyInteger('DoorVariableID', 0);
        $this->RegisterPropertyBoolean('ResetOnPowerOff', false);
        $this->RegisterPropertyInteger('AutoResetMinutes', 0);
        $this->RegisterPropertyFloat('PricePerKWh', 0.35);
        $this->RegisterPropertyInteger('ScriptID', 0);

        // Laufzeitdaten (überstehen einen Neustart)
        $this->RegisterAttributeInteger('RunStart', 0);
        $this->RegisterAttributeInteger('AboveSince', 0);
        $this->RegisterAttributeInteger('BelowSince', 0);
        $this->RegisterAttributeInteger('SpikeSince', 0);
        $this->RegisterAttributeInteger('IntegratedUntil', 0);
        $this->RegisterAttributeInteger('FinishedAt', 0);
        $this->RegisterAttributeInteger('RepeatCount', 0);
        $this->RegisterAttributeFloat('LastPower', 0.0);
        $this->RegisterAttributeFloat('EnergyWh', 0.0);
        $this->RegisterAttributeFloat('CounterStart', -1.0);
        $this->RegisterAttributeString('SavedVolumes', '{}');
        $this->RegisterAttributeString('PendingText', '');
        $this->RegisterAttributeString('History', '[]');

        // Timer
        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerCheck", "");');
        $this->RegisterTimer('RepeatTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerRepeat", "");');
        $this->RegisterTimer('RestoreTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerRestore", "");');
        $this->RegisterTimer('QuietTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerQuiet", "");');
        $this->RegisterTimer('AutoResetTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerAutoReset", "");');

        $this->CreateProfiles();
    }

    public function Destroy()
    {
        parent::Destroy();
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($senderID, $message);
            }
        }
        foreach ($this->GetReferenceList() as $referenceID) {
            $this->UnregisterReference($referenceID);
        }
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        $this->CreateProfiles();
        $this->RegisterVariableInteger('Status', 'Status', 'FMELD.Status', 1);
        $this->RegisterVariableInteger('Runtime', 'Laufzeit', 'FMELD.Minutes', 2);
        $this->RegisterVariableInteger('StartTime', 'Gestartet', '~UnixTimestamp', 3);
        $this->RegisterVariableInteger('ExpectedEnd', 'Voraussichtliches Ende', '~UnixTimestamp', 4);
        $this->RegisterVariableInteger('EndTime', 'Zuletzt fertig', '~UnixTimestamp', 5);
        $this->RegisterVariableFloat('Energy', 'Energie (Durchgang)', '~Electricity', 6);
        $this->RegisterVariableFloat('Cost', 'Kosten (Durchgang)', '~Euro', 7);
        $this->RegisterVariableInteger('Cycles', 'Anzahl Durchgänge', '', 8);
        $announceIsNew = @IPS_GetObjectIDByIdent('AnnouncementsEnabled', $this->InstanceID) === false;
        $this->RegisterVariableBoolean('AnnouncementsEnabled', 'Ansagen aktiv', '~Switch', 9);
        $this->RegisterVariableInteger('Acknowledge', 'Quittieren', 'FMELD.Acknowledge', 10);
        $this->EnableAction('AnnouncementsEnabled');
        $this->EnableAction('Acknowledge');

        if ($announceIsNew) {
            // Erstinbetriebnahme: Ansagen standardmäßig aktiv
            $this->SetValue('AnnouncementsEnabled', true);
        }

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $powerID = $this->ReadPropertyInteger('PowerVariableID');
        if (!$this->IsNumericVariable($powerID)) {
            $this->StopAllTimers();
            $this->SetStatus(self::STATUS_INVALID_POWER_VARIABLE);
            return;
        }
        $this->RegisterMessage($powerID, VM_UPDATE);
        $this->RegisterReference($powerID);

        foreach (['EnergyVariableID', 'SwitchVariableID', 'DoorVariableID'] as $property) {
            $id = $this->ReadPropertyInteger($property);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterReference($id);
                if ($property !== 'EnergyVariableID') {
                    $this->RegisterMessage($id, VM_UPDATE);
                }
            }
        }
        $hmID = $this->ReadPropertyInteger('HMInstanceID');
        if ($hmID > 0 && IPS_InstanceExists($hmID)) {
            $this->RegisterReference($hmID);
        }
        $scriptID = $this->ReadPropertyInteger('ScriptID');
        if ($scriptID > 0 && IPS_ScriptExists($scriptID)) {
            $this->RegisterReference($scriptID);
        }

        $speakersValid = true;
        foreach ($this->GetSpeakers(false) as $speaker) {
            $id = (int) $speaker['InstanceID'];
            if ($id > 0 && IPS_InstanceExists($id)) {
                $this->RegisterReference($id);
                if (IPS_GetInstance($id)['ModuleInfo']['ModuleID'] !== self::ECHO_MODULE_ID) {
                    $speakersValid = false;
                }
            } else {
                $speakersValid = false;
            }
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->StopAllTimers();
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        $this->SetStatus($speakersValid ? IS_ACTIVE : self::STATUS_INVALID_SPEAKER);

        // Nach Änderungen und nach Neustart den aktuellen Wert neu bewerten
        $this->ProcessSample((float) GetValue($powerID));

        if ($this->GetValue('Status') === self::STATE_FINISHED) {
            $this->ScheduleFinishedTimers(false);
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        if ($Message !== VM_UPDATE || !$this->ReadPropertyBoolean('Active')) {
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('PowerVariableID')) {
            $this->ProcessSample((float) $Data[0]);
            return;
        }

        $changed = (bool) ($Data[1] ?? true);
        if (!$changed) {
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('DoorVariableID') && $this->IsTruthy($Data[0])) {
            $this->SendDebug('Tür', 'Tür geöffnet', 0);
            if ($this->GetValue('Status') === self::STATE_FINISHED) {
                $this->Acknowledge();
            }
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('SwitchVariableID') && !$this->IsTruthy($Data[0])) {
            $this->SendDebug('Schalter', 'Steckdose ausgeschaltet', 0);
            if (!$this->Lock()) {
                return;
            }
            try {
                $this->ResetToIdle(self::STATE_OFF);
            } finally {
                $this->Unlock();
            }
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'AnnouncementsEnabled':
                $this->SetValue('AnnouncementsEnabled', (bool) $Value);
                break;
            case 'Acknowledge':
                $this->Acknowledge();
                break;
            case 'TimerCheck':
                $this->OnCheckTimer();
                break;
            case 'TimerRepeat':
                $this->OnRepeatTimer();
                break;
            case 'TimerRestore':
                $this->RestoreVolumes();
                break;
            case 'TimerQuiet':
                $this->OnQuietTimer();
                break;
            case 'TimerAutoReset':
                $this->SetTimerInterval('AutoResetTimer', 0);
                $this->Acknowledge();
                break;
            default:
                throw new Exception('Ungültiger Ident: ' . $Ident);
        }
    }

    // ------------------------------------------------------------------
    // Öffentliche Funktionen (FMELD_*)
    // ------------------------------------------------------------------

    /** Fertigmeldung quittieren: Erinnerungen stoppen, Status auf Bereit/Aus setzen. */
    public function Acknowledge(): bool
    {
        if (!$this->Lock()) {
            return false;
        }
        try {
            if ($this->GetValue('Status') !== self::STATE_FINISHED) {
                return false;
            }
            $this->SendDebug('Status', 'Fertigmeldung quittiert', 0);
            $this->ResetToIdle(null);
            return true;
        } finally {
            $this->Unlock();
        }
    }

    /** Beliebigen Text sofort auf den konfigurierten Echos ausgeben (ignoriert die Ruhezeit). */
    public function Speak(string $Text): bool
    {
        return $this->SpeakNow($Text);
    }

    /** Fertigmeldung mit Beispielwerten ausgeben. */
    public function TestAnnouncement(): bool
    {
        $context = [
            'duration' => 5400,
            'energy'   => 0.85,
            'cost'     => 0.85 * $this->ReadPropertyFloat('PricePerKWh'),
            'start'    => time() - 5400,
            'end'      => time(),
            'since'    => 0,
            'expected' => 0,
        ];
        return $this->SpeakNow($this->RenderText($this->ReadPropertyString('TextFinished'), $context));
    }

    /** Leistungswert simulieren (zum Testen ohne laufendes Gerät). */
    public function SimulatePower(float $Power): void
    {
        $this->SendDebug('Simulation', sprintf('%.1f W', $Power), 0);
        $this->ProcessSample($Power);
    }

    /** Aktuellen Gerätestatus abfragen (0 = Aus, 1 = Bereit, 2 = Läuft, 3 = Fertig). */
    public function GetState(): int
    {
        return (int) $this->GetValue('Status');
    }

    /** Vorlage eines Gerätetyps ins Konfigurationsformular laden. */
    public function LoadPreset(int $DeviceType): void
    {
        if (!isset(self::PRESETS[$DeviceType])) {
            return;
        }
        foreach (self::PRESETS[$DeviceType] as $field => $value) {
            $this->UpdateFormField($field, 'value', is_string($value) ? $value : json_encode($value));
        }
    }

    /**
     * Sucht zu einem HomeMatic- oder HomeMatic-IP-Kanal die Variablen POWER, ENERGY_COUNTER und STATE
     * über alle Kanäle desselben Geräts (gleiche Seriennummer) und trägt sie ins Formular ein.
     */
    public function FindDeviceVariables(int $HMInstanceID): string
    {
        if ($HMInstanceID <= 0 || !IPS_InstanceExists($HMInstanceID)) {
            return 'Bitte zuerst eine HomeMatic-Instanz auswählen.';
        }
        $candidates = [$HMInstanceID];
        $address = $this->GetHMAddress($HMInstanceID);
        if ($address !== '') {
            $serial = explode(':', $address)[0];
            foreach (IPS_GetInstanceListByModuleID(self::HM_DEVICE_MODULE_ID) as $id) {
                if ($id !== $HMInstanceID && explode(':', $this->GetHMAddress($id))[0] === $serial) {
                    $candidates[] = $id;
                }
            }
        }

        $found = ['POWER' => 0, 'ENERGY_COUNTER' => 0, 'STATE' => 0];
        foreach ($candidates as $id) {
            foreach (array_keys($found) as $ident) {
                if ($found[$ident] === 0) {
                    $vid = @IPS_GetObjectIDByIdent($ident, $id);
                    if ($vid !== false && $vid > 0 && IPS_VariableExists($vid)) {
                        $found[$ident] = $vid;
                    }
                }
            }
        }

        if ($found['POWER'] === 0) {
            return 'Keine Leistungsvariable (POWER) gefunden. Bitte den Messkanal des Aktors wählen ' .
                '(HM-ES-PMSw1-Pl: Kanal 2, HmIP-PSM: Kanal 6) oder die Variable manuell eintragen.';
        }

        $this->UpdateFormField('PowerVariableID', 'value', (string) $found['POWER']);
        $result = "Gefunden:\nLeistung: " . IPS_GetLocation($found['POWER']);
        if ($found['ENERGY_COUNTER'] > 0) {
            $this->UpdateFormField('EnergyVariableID', 'value', (string) $found['ENERGY_COUNTER']);
            $this->UpdateFormField('EnergyUnit', 'value', '0');
            $result .= "\nEnergiezähler: " . IPS_GetLocation($found['ENERGY_COUNTER']);
        }
        if ($found['STATE'] > 0) {
            $this->UpdateFormField('SwitchVariableID', 'value', (string) $found['STATE']);
            $result .= "\nSchaltzustand: " . IPS_GetLocation($found['STATE']);
        }
        return $result . "\n\nBitte Änderungen übernehmen.";
    }

    // ------------------------------------------------------------------
    // Zustandsautomat
    // ------------------------------------------------------------------

    /** Zeitquelle (für Tests überschreibbar). */
    protected function Now(): int
    {
        return time();
    }

    private function ProcessSample(float $power): void
    {
        if (!$this->Lock()) {
            return;
        }
        try {
            $now = $this->Now();
            $this->Integrate($now);
            $this->WriteAttributeFloat('LastPower', $power);
            $this->Evaluate($power, $now);
        } finally {
            $this->Unlock();
        }
    }

    private function OnCheckTimer(): void
    {
        if (!$this->Lock()) {
            return;
        }
        try {
            $now = $this->Now();
            $this->Integrate($now);
            $this->Evaluate($this->ReadAttributeFloat('LastPower'), $now);
        } finally {
            $this->Unlock();
        }
    }

    /** Energie seit der letzten Messung aufsummieren (Leistung bleibt bis zur nächsten Meldung konstant). */
    private function Integrate(int $now): void
    {
        $until = $this->ReadAttributeInteger('IntegratedUntil');
        if ($this->GetValue('Status') === self::STATE_RUNNING && $until > 0 && $now > $until) {
            $dt = min($now - $until, self::MAX_INTEGRATION_GAP);
            $energy = $this->ReadAttributeFloat('EnergyWh') + $this->ReadAttributeFloat('LastPower') * $dt / 3600;
            $this->WriteAttributeFloat('EnergyWh', $energy);
        }
        $this->WriteAttributeInteger('IntegratedUntil', $now);
    }

    private function Evaluate(float $power, int $now): void
    {
        $state = (int) $this->GetValue('Status');

        if ($state === self::STATE_RUNNING) {
            $this->EvaluateRunning($power, $now);
        } else {
            $this->EvaluateIdle($state, $power, $now);
        }

        $needTimer = $this->GetValue('Status') === self::STATE_RUNNING || $this->ReadAttributeInteger('AboveSince') > 0;
        $interval = $needTimer ? self::CHECK_INTERVAL_MS : 0;
        if ($this->GetTimerInterval('CheckTimer') !== $interval) {
            $this->SetTimerInterval('CheckTimer', $interval);
        }
    }

    private function EvaluateIdle(int $state, float $power, int $now): void
    {
        if ($power >= $this->ReadPropertyFloat('StartThreshold')) {
            $above = $this->ReadAttributeInteger('AboveSince');
            if ($above === 0) {
                $above = $now;
                $this->WriteAttributeInteger('AboveSince', $above);
                $this->SendDebug('Erkennung', sprintf('Startschwelle überschritten (%.1f W)', $power), 0);
            }
            if ($now - $above >= $this->ReadPropertyInteger('StartDelay')) {
                $this->StartRun($above, $now);
            }
            return;
        }

        if ($this->ReadAttributeInteger('AboveSince') > 0) {
            $this->SendDebug('Erkennung', 'Start verworfen (zu kurz über Startschwelle)', 0);
            $this->WriteAttributeInteger('AboveSince', 0);
        }

        $offThreshold = $this->ReadPropertyFloat('OffThreshold');
        $isOff = $offThreshold > 0 && $power < $offThreshold;

        if ($state === self::STATE_FINISHED) {
            if ($isOff && $this->ReadPropertyBoolean('ResetOnPowerOff')) {
                $this->SendDebug('Status', 'Gerät ausgeschaltet, Fertigmeldung automatisch quittiert', 0);
                $this->ResetToIdle(self::STATE_OFF);
            }
            return;
        }

        $newState = $isOff ? self::STATE_OFF : self::STATE_READY;
        if ($newState !== $state) {
            $this->SetState($newState);
        }
    }

    private function EvaluateRunning(float $power, int $now): void
    {
        $runStart = $this->ReadAttributeInteger('RunStart');
        $this->UpdateLiveValues($now);

        if ($power < $this->ReadPropertyFloat('StopThreshold')) {
            $this->WriteAttributeInteger('SpikeSince', 0);
            $below = $this->ReadAttributeInteger('BelowSince');
            if ($below === 0) {
                $below = $now;
                $this->WriteAttributeInteger('BelowSince', $below);
                $this->SendDebug('Erkennung', sprintf('Stoppschwelle unterschritten (%.1f W)', $power), 0);
            }
            if ($now - $below >= $this->ReadPropertyInteger('StopDelay')) {
                if ($below - $runStart >= $this->ReadPropertyInteger('MinRunTime') * 60) {
                    $this->FinishRun($below, $now);
                } else {
                    $this->SendDebug('Erkennung', 'Fehlstart: Mindestlaufzeit nicht erreicht', 0);
                    $this->AbortRun($power);
                }
            }
            return;
        }

        // Leistung wieder über Stoppschwelle: kurze Spitzen (z. B. Knitterschutz) tolerieren
        $below = $this->ReadAttributeInteger('BelowSince');
        if ($below > 0) {
            $spike = $this->ReadAttributeInteger('SpikeSince');
            if ($spike === 0) {
                $spike = $now;
                $this->WriteAttributeInteger('SpikeSince', $spike);
            }
            if ($now - $spike >= $this->ReadPropertyInteger('SpikeTolerance')) {
                $this->SendDebug('Erkennung', 'Gerät läuft weiter', 0);
                $this->WriteAttributeInteger('BelowSince', 0);
                $this->WriteAttributeInteger('SpikeSince', 0);
            }
        }
    }

    private function StartRun(int $start, int $now): void
    {
        $this->StopReminders();
        $this->SetTimerInterval('AutoResetTimer', 0);

        $this->WriteAttributeInteger('RunStart', $start);
        $this->WriteAttributeInteger('AboveSince', 0);
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->WriteAttributeInteger('IntegratedUntil', $now);
        $this->WriteAttributeFloat('EnergyWh', $this->ReadAttributeFloat('LastPower') * ($now - $start) / 3600);
        $counter = $this->ReadCounter();
        $this->WriteAttributeFloat('CounterStart', $counter ?? -1.0);

        $average = $this->GetAverageDuration();
        $this->SetState(self::STATE_RUNNING);
        $this->SetValue('StartTime', $start);
        $this->SetValue('ExpectedEnd', $average > 0 ? $start + $average : 0);
        $this->SetValue('Runtime', intdiv($now - $start, 60));
        $this->SetValue('Energy', 0.0);
        $this->SetValue('Cost', 0.0);

        $context = $this->BuildContext($now, $now);
        $this->SendDebug('Status', 'Programm gestartet', 0);
        $startText = trim($this->ReadPropertyString('TextStart'));
        if ($startText !== '') {
            $this->Announce($this->RenderText($startText, $context));
        }
        $this->RunUserScript('Start', '', $context);
    }

    private function FinishRun(int $end, int $now): void
    {
        $context = $this->BuildContext($end, $now);

        $this->SetValue('Runtime', intdiv($context['duration'], 60));
        $this->SetValue('Energy', round($context['energy'], 3));
        $this->SetValue('Cost', round($context['cost'], 2));
        $this->SetValue('EndTime', $end);
        $this->SetValue('ExpectedEnd', 0);
        $this->SetValue('Cycles', $this->GetValue('Cycles') + 1);
        $this->AddHistory($context['duration']);

        $this->WriteAttributeInteger('FinishedAt', $end);
        $this->WriteAttributeInteger('RepeatCount', 0);
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->SetState(self::STATE_FINISHED);

        $this->SendDebug('Status', sprintf('Programm fertig nach %d min, %.3f kWh', intdiv($context['duration'], 60), $context['energy']), 0);
        $text = $this->RenderText($this->ReadPropertyString('TextFinished'), $context);
        $this->Announce($text);
        $this->ScheduleFinishedTimers(true);
        $this->RunUserScript('Finished', $text, $context);
    }

    private function AbortRun(float $power): void
    {
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->SetValue('ExpectedEnd', 0);
        $offThreshold = $this->ReadPropertyFloat('OffThreshold');
        $this->SetState($offThreshold > 0 && $power < $offThreshold ? self::STATE_OFF : self::STATE_READY);
    }

    /** Fertig/Läuft beenden und in Ruhezustand wechseln ($state null = anhand der Leistung bestimmen). */
    private function ResetToIdle(?int $state): void
    {
        $this->StopReminders();
        $this->SetTimerInterval('AutoResetTimer', 0);
        $this->WriteAttributeInteger('AboveSince', 0);
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->SetValue('ExpectedEnd', 0);
        $this->SetTimerInterval('CheckTimer', 0);
        if ($state === null) {
            $offThreshold = $this->ReadPropertyFloat('OffThreshold');
            $state = ($offThreshold > 0 && $this->ReadAttributeFloat('LastPower') < $offThreshold) ? self::STATE_OFF : self::STATE_READY;
        }
        $this->SetState($state);
    }

    private function SetState(int $state): void
    {
        if ($this->GetValue('Status') !== $state) {
            $names = ['Aus', 'Bereit', 'Läuft', 'Fertig'];
            $this->SendDebug('Status', 'Neuer Status: ' . $names[$state], 0);
            $this->SetValue('Status', $state);
        }
    }

    private function UpdateLiveValues(int $now): void
    {
        $context = $this->BuildContext($now, $now);
        $minutes = intdiv($context['duration'], 60);
        if ($this->GetValue('Runtime') !== $minutes) {
            $this->SetValue('Runtime', $minutes);
        }
        $this->SetValue('Energy', round($context['energy'], 3));
        $this->SetValue('Cost', round($context['cost'], 2));
    }

    // ------------------------------------------------------------------
    // Erinnerungen, Ruhezeit, Auto-Quittierung
    // ------------------------------------------------------------------

    private function ScheduleFinishedTimers(bool $fresh): void
    {
        $interval = $this->ReadPropertyInteger('RepeatInterval');
        $repeatOpen = $this->ReadAttributeInteger('RepeatCount') < $this->ReadPropertyInteger('RepeatMax');
        $this->SetTimerInterval('RepeatTimer', ($interval > 0 && $repeatOpen) ? $interval * 60000 : 0);

        $autoReset = $this->ReadPropertyInteger('AutoResetMinutes');
        if ($autoReset <= 0) {
            $this->SetTimerInterval('AutoResetTimer', 0);
            return;
        }
        $remaining = $autoReset * 60;
        if (!$fresh) {
            $remaining -= $this->Now() - $this->ReadAttributeInteger('FinishedAt');
        }
        $this->SetTimerInterval('AutoResetTimer', max(1, $remaining) * 1000);
    }

    private function OnRepeatTimer(): void
    {
        if ($this->GetValue('Status') !== self::STATE_FINISHED) {
            $this->SetTimerInterval('RepeatTimer', 0);
            return;
        }
        if ($this->IsQuietTime($this->Now())) {
            $this->SendDebug('Erinnerung', 'Übersprungen (Ruhezeit)', 0);
            return;
        }
        $count = $this->ReadAttributeInteger('RepeatCount') + 1;
        $this->WriteAttributeInteger('RepeatCount', $count);
        if ($count >= $this->ReadPropertyInteger('RepeatMax')) {
            $this->SetTimerInterval('RepeatTimer', 0);
        }
        $context = $this->BuildContext($this->ReadAttributeInteger('FinishedAt'), $this->Now());
        $this->SendDebug('Erinnerung', sprintf('Erinnerung %d', $count), 0);
        $this->SpeakIfEnabled($this->RenderText($this->ReadPropertyString('TextRepeat'), $context));
    }

    private function OnQuietTimer(): void
    {
        $this->SetTimerInterval('QuietTimer', 0);
        $text = $this->ReadAttributeString('PendingText');
        $this->WriteAttributeString('PendingText', '');
        if ($text === '') {
            return;
        }
        // Nur nachholen, wenn die Fertigmeldung noch aktuell ist
        if ($this->GetValue('Status') !== self::STATE_FINISHED) {
            $this->SendDebug('Ruhezeit', 'Nachholen entfällt (bereits quittiert)', 0);
            return;
        }
        $this->SpeakIfEnabled($text);
    }

    private function StopReminders(): void
    {
        $this->SetTimerInterval('RepeatTimer', 0);
        $this->SetTimerInterval('QuietTimer', 0);
        $this->WriteAttributeString('PendingText', '');
        $this->WriteAttributeInteger('RepeatCount', 0);
    }

    private function StopAllTimers(): void
    {
        foreach (['CheckTimer', 'RepeatTimer', 'RestoreTimer', 'QuietTimer', 'AutoResetTimer'] as $timer) {
            $this->SetTimerInterval($timer, 0);
        }
    }

    private function IsQuietTime(int $now): bool
    {
        if (!$this->ReadPropertyBoolean('QuietEnabled')) {
            return false;
        }
        $start = $this->TimeToMinutes($this->ReadPropertyString('QuietStart'));
        $end = $this->TimeToMinutes($this->ReadPropertyString('QuietEnd'));
        if ($start === $end) {
            return false;
        }
        $current = (int) date('G', $now) * 60 + (int) date('i', $now);
        if ($start < $end) {
            return $current >= $start && $current < $end;
        }
        return $current >= $start || $current < $end;
    }

    private function SecondsUntilQuietEnd(int $now): int
    {
        $time = json_decode($this->ReadPropertyString('QuietEnd'), true) ?: [];
        $end = mktime((int) ($time['hour'] ?? 7), (int) ($time['minute'] ?? 0), 0, (int) date('n', $now), (int) date('j', $now), (int) date('Y', $now));
        if ($end <= $now) {
            $end = strtotime('+1 day', $end);
        }
        return max(1, $end - $now);
    }

    private function TimeToMinutes(string $json): int
    {
        $time = json_decode($json, true) ?: [];
        return (int) ($time['hour'] ?? 0) * 60 + (int) ($time['minute'] ?? 0);
    }

    // ------------------------------------------------------------------
    // Alexa-Ausgabe
    // ------------------------------------------------------------------

    /** Ausgabe unter Beachtung von Ansagen-Schalter und Ruhezeit. */
    private function Announce(string $text): void
    {
        if (!$this->GetValue('AnnouncementsEnabled')) {
            $this->SendDebug('Ansage', 'Ansagen deaktiviert: ' . $text, 0);
            return;
        }
        $now = $this->Now();
        if ($this->IsQuietTime($now)) {
            if ($this->ReadPropertyInteger('QuietMode') === 1) {
                $this->WriteAttributeString('PendingText', $text);
                $this->SetTimerInterval('QuietTimer', $this->SecondsUntilQuietEnd($now) * 1000);
                $this->SendDebug('Ansage', 'Ruhezeit, wird nachgeholt: ' . $text, 0);
            } else {
                $this->SendDebug('Ansage', 'Ruhezeit, verworfen: ' . $text, 0);
            }
            return;
        }
        $this->SpeakNow($text);
    }

    private function SpeakIfEnabled(string $text): void
    {
        if ($this->GetValue('AnnouncementsEnabled')) {
            $this->SpeakNow($text);
        }
    }

    private function SpeakNow(string $text): bool
    {
        $text = trim($text);
        if ($text === '') {
            return false;
        }
        $speakers = $this->GetSpeakers(true);
        if (count($speakers) === 0) {
            $this->SendDebug('Ansage', 'Kein aktives Echo-Gerät konfiguriert', 0);
            return false;
        }
        if (!function_exists('ECHOREMOTE_TextToSpeech')) {
            $this->LogMessage('Modul "Echo Remote" ist nicht installiert, Ansage nicht möglich', KL_ERROR);
            return false;
        }

        $restore = $this->ReadPropertyBoolean('RestoreVolume');
        $saved = json_decode($this->ReadAttributeString('SavedVolumes'), true) ?: [];

        // 1. Lautstärken setzen (ursprüngliche Lautstärke nur merken, wenn nicht schon eine Wiederherstellung aussteht)
        foreach ($speakers as $speaker) {
            $id = (int) $speaker['InstanceID'];
            $volume = (int) $speaker['Volume'];
            if ($volume <= 0) {
                continue;
            }
            if ($restore && !isset($saved[(string) $id])) {
                $current = $this->GetEchoVolume($id);
                if ($current !== null && $current !== $volume) {
                    $saved[(string) $id] = $current;
                }
            }
            $this->CallEcho('ECHOREMOTE_SetVolume', $id, $volume);
        }

        // 2. Ausgabe
        $success = false;
        if ($this->ReadPropertyInteger('AnnouncementMode') === 1) {
            // Ankündigung wird von Amazon an alle Echos verteilt: nur einmal auslösen
            $success = $this->CallEcho('ECHOREMOTE_Announcement', (int) $speakers[0]['InstanceID'], $text);
        } else {
            foreach ($speakers as $speaker) {
                $success = $this->CallEcho('ECHOREMOTE_TextToSpeech', (int) $speaker['InstanceID'], $text) || $success;
            }
        }
        $this->SendDebug('Ansage', ($success ? 'OK: ' : 'FEHLER: ') . $text, 0);

        // 3. Lautstärke später wiederherstellen
        if ($restore && count($saved) > 0) {
            $this->WriteAttributeString('SavedVolumes', json_encode($saved));
            $delay = 6 + (int) ceil(mb_strlen($text) / 12);
            $this->SetTimerInterval('RestoreTimer', $delay * 1000);
        }
        return $success;
    }

    private function RestoreVolumes(): void
    {
        $this->SetTimerInterval('RestoreTimer', 0);
        $saved = json_decode($this->ReadAttributeString('SavedVolumes'), true) ?: [];
        $this->WriteAttributeString('SavedVolumes', '{}');
        foreach ($saved as $id => $volume) {
            if (IPS_InstanceExists((int) $id)) {
                $this->CallEcho('ECHOREMOTE_SetVolume', (int) $id, (int) $volume);
                $this->SendDebug('Lautstärke', sprintf('Echo %d zurück auf %d %%', $id, $volume), 0);
            }
        }
    }

    private function CallEcho(string $function, int $instanceID, $argument): bool
    {
        if (!function_exists($function)) {
            $this->SendDebug('Echo', $function . ' nicht verfügbar', 0);
            return false;
        }
        try {
            return (bool) $function($instanceID, $argument);
        } catch (Throwable $e) {
            $this->LogMessage(sprintf('%s(%d) fehlgeschlagen: %s', $function, $instanceID, $e->getMessage()), KL_WARNING);
            return false;
        }
    }

    private function GetEchoVolume(int $instanceID): ?int
    {
        $vid = @IPS_GetObjectIDByIdent('EchoVolume', $instanceID);
        if ($vid === false || $vid <= 0 || !IPS_VariableExists($vid)) {
            return null;
        }
        return (int) GetValue($vid);
    }

    private function GetSpeakers(bool $activeOnly): array
    {
        $list = json_decode($this->ReadPropertyString('Speakers'), true);
        if (!is_array($list)) {
            return [];
        }
        $result = [];
        foreach ($list as $entry) {
            $id = (int) ($entry['InstanceID'] ?? 0);
            if ($activeOnly && (!($entry['Active'] ?? true) || $id <= 0 || !IPS_InstanceExists($id))) {
                continue;
            }
            $result[] = ['InstanceID' => $id, 'Volume' => (int) ($entry['Volume'] ?? 0), 'Active' => (bool) ($entry['Active'] ?? true)];
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Texte und Kennzahlen
    // ------------------------------------------------------------------

    private function BuildContext(int $end, int $now): array
    {
        $start = $this->ReadAttributeInteger('RunStart');
        $energy = $this->CalculateEnergyKWh();
        return [
            'start'    => $start,
            'end'      => $end,
            'duration' => max(0, $end - $start),
            'energy'   => $energy,
            'cost'     => $energy * $this->ReadPropertyFloat('PricePerKWh'),
            'since'    => max(0, $now - $this->ReadAttributeInteger('FinishedAt')),
            'expected' => (int) $this->GetValue('ExpectedEnd'),
        ];
    }

    private function CalculateEnergyKWh(): float
    {
        $integrated = $this->ReadAttributeFloat('EnergyWh') / 1000;
        $counterStart = $this->ReadAttributeFloat('CounterStart');
        $counter = $this->ReadCounter();
        if ($counter !== null && $counterStart >= 0) {
            $delta = $counter - $counterStart;
            if ($this->ReadPropertyInteger('EnergyUnit') === 0) {
                $delta /= 1000;
            }
            // Zählerrücksetzung (Stromausfall/Überlauf) oder noch kein neuer Zählerwert: Integration verwenden
            if ($delta > 0) {
                return $delta;
            }
        }
        return $integrated;
    }

    private function ReadCounter(): ?float
    {
        $id = $this->ReadPropertyInteger('EnergyVariableID');
        if (!$this->IsNumericVariable($id)) {
            return null;
        }
        return (float) GetValue($id);
    }

    private function RenderText(string $template, array $context): string
    {
        $replace = [
            '{name}'     => $this->ReadPropertyString('ApplianceName'),
            '{dauer}'    => $this->SpokenDuration($context['duration']),
            '{energie}'  => number_format($context['energy'], 2, ',', ''),
            '{kosten}'   => $this->SpokenCost($context['cost']),
            '{start}'    => $context['start'] > 0 ? date('H:i', $context['start']) : '',
            '{uhrzeit}'  => date('H:i', $context['end'] > 0 ? $context['end'] : $this->Now()),
            '{seit}'     => $this->SpokenDuration($context['since']),
            '{ende}'     => $context['expected'] > 0 ? date('H:i', $context['expected']) . ' Uhr' : 'unbekannt',
        ];
        return trim(strtr($template, $replace));
    }

    private function SpokenDuration(int $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        if ($minutes < 1) {
            return 'unter einer Minute';
        }
        $hours = intdiv($minutes, 60);
        $minutes %= 60;
        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours === 1 ? '1 Stunde' : $hours . ' Stunden';
        }
        if ($minutes > 0) {
            $parts[] = $minutes === 1 ? '1 Minute' : $minutes . ' Minuten';
        }
        return implode(' und ', $parts);
    }

    private function SpokenCost(float $euro): string
    {
        $cents = (int) round($euro * 100);
        if ($cents < 100) {
            return $cents . ' Cent';
        }
        $euros = intdiv($cents, 100);
        $rest = $cents % 100;
        return $euros . ' Euro' . ($rest > 0 ? ' ' . $rest : '');
    }

    private function AddHistory(int $duration): void
    {
        if ($duration <= 0) {
            return;
        }
        $history = json_decode($this->ReadAttributeString('History'), true) ?: [];
        $history[] = $duration;
        $this->WriteAttributeString('History', json_encode(array_slice($history, -self::HISTORY_SIZE)));
    }

    private function GetAverageDuration(): int
    {
        $history = json_decode($this->ReadAttributeString('History'), true) ?: [];
        return count($history) > 0 ? (int) round(array_sum($history) / count($history)) : 0;
    }

    private function RunUserScript(string $event, string $text, array $context): void
    {
        $scriptID = $this->ReadPropertyInteger('ScriptID');
        if ($scriptID <= 0 || !IPS_ScriptExists($scriptID)) {
            return;
        }
        IPS_RunScriptEx($scriptID, [
            'FM_EVENT'    => $event,
            'FM_INSTANCE' => (string) $this->InstanceID,
            'FM_NAME'     => $this->ReadPropertyString('ApplianceName'),
            'FM_TEXT'     => $text,
            'FM_DURATION' => (string) $context['duration'],
            'FM_ENERGY'   => sprintf('%.3f', $context['energy']),
            'FM_COST'     => sprintf('%.2f', $context['cost']),
        ]);
    }

    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------

    private function GetHMAddress(int $instanceID): string
    {
        if (!IPS_InstanceExists($instanceID) || IPS_GetInstance($instanceID)['ModuleInfo']['ModuleID'] !== self::HM_DEVICE_MODULE_ID) {
            return '';
        }
        $address = @IPS_GetProperty($instanceID, 'Address');
        return is_string($address) ? $address : '';
    }

    private function IsNumericVariable(int $id): bool
    {
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return false;
        }
        $type = IPS_GetVariable($id)['VariableType'];
        return $type === VARIABLETYPE_INTEGER || $type === VARIABLETYPE_FLOAT;
    }

    private function IsTruthy($value): bool
    {
        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['', '0', 'false', 'off', 'aus', 'geschlossen', 'closed'], true);
        }
        return (bool) $value;
    }

    private function Lock(): bool
    {
        if (IPS_SemaphoreEnter('FMELD_' . $this->InstanceID, 5000)) {
            return true;
        }
        $this->SendDebug('Lock', 'Zeitüberschreitung', 0);
        return false;
    }

    private function Unlock(): void
    {
        IPS_SemaphoreLeave('FMELD_' . $this->InstanceID);
    }

    private function CreateProfiles(): void
    {
        if (!IPS_VariableProfileExists('FMELD.Status')) {
            IPS_CreateVariableProfile('FMELD.Status', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('FMELD.Status', 'Information');
            IPS_SetVariableProfileAssociation('FMELD.Status', self::STATE_OFF, 'Aus', 'Power', 0x808080);
            IPS_SetVariableProfileAssociation('FMELD.Status', self::STATE_READY, 'Bereit', 'Sleep', 0x2E86DE);
            IPS_SetVariableProfileAssociation('FMELD.Status', self::STATE_RUNNING, 'Läuft', 'Motion', 0xF39C12);
            IPS_SetVariableProfileAssociation('FMELD.Status', self::STATE_FINISHED, 'Fertig', 'Ok', 0x27AE60);
        }
        if (!IPS_VariableProfileExists('FMELD.Minutes')) {
            IPS_CreateVariableProfile('FMELD.Minutes', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('FMELD.Minutes', 'Clock');
            IPS_SetVariableProfileText('FMELD.Minutes', '', ' min');
        }
        if (!IPS_VariableProfileExists('FMELD.Acknowledge')) {
            IPS_CreateVariableProfile('FMELD.Acknowledge', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('FMELD.Acknowledge', 'Ok');
            IPS_SetVariableProfileAssociation('FMELD.Acknowledge', 0, 'Quittieren', '', 0x27AE60);
        }
    }
}
