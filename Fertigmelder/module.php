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
    private const ARCHIVE_MODULE_ID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const WEBFRONT_MODULE_ID = '{3565B1F2-8F7B-4311-A4B6-1BF1D868F39E}';

    // Instanzstatus
    private const STATUS_INVALID_POWER_VARIABLE = 201;
    private const STATUS_INVALID_SPEAKER = 202;
    private const STATUS_UNREACHABLE = 203;

    private const CHECK_INTERVAL_MS = 15000;
    private const MAX_INTEGRATION_GAP = 900; // Sekunden: größere Lücken (z. B. Neustart) nicht hochrechnen
    private const HISTORY_SIZE = 5;

    /**
     * Vorlagen je Gerätetyp. Werte sind praxiserprobte Startpunkte und lassen sich im Formular anpassen.
     */
    private const PRESETS = [
        1 => ['ApplianceName' => 'Waschmaschine', 'StartThreshold' => 15.0, 'StartDelay' => 60, 'StopThreshold' => 4.0, 'StopDelay' => 300, 'MinRunTime' => 10, 'SpikeTolerance' => 30, 'OffThreshold' => 0.5, 'OffDelay' => 60, 'AfterRunGuard' => 0, 'TextFinished' => 'Die Waschmaschine ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Die Waschmaschine ist seit {seit} fertig.'],
        2 => ['ApplianceName' => 'Trockner', 'StartThreshold' => 100.0, 'StartDelay' => 60, 'StopThreshold' => 20.0, 'StopDelay' => 180, 'MinRunTime' => 10, 'SpikeTolerance' => 60, 'OffThreshold' => 0.5, 'OffDelay' => 60, 'AfterRunGuard' => 30, 'TextFinished' => 'Der Trockner ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Der Trockner ist seit {seit} fertig.'],
        3 => ['ApplianceName' => 'Wärmepumpentrockner', 'StartThreshold' => 50.0, 'StartDelay' => 60, 'StopThreshold' => 10.0, 'StopDelay' => 240, 'MinRunTime' => 15, 'SpikeTolerance' => 60, 'OffThreshold' => 0.5, 'OffDelay' => 60, 'AfterRunGuard' => 30, 'TextFinished' => 'Der Trockner ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Der Trockner ist seit {seit} fertig.'],
        4 => ['ApplianceName' => 'Spülmaschine', 'StartThreshold' => 15.0, 'StartDelay' => 60, 'StopThreshold' => 3.0, 'StopDelay' => 600, 'MinRunTime' => 20, 'SpikeTolerance' => 30, 'OffThreshold' => 0.5, 'OffDelay' => 60, 'AfterRunGuard' => 0, 'TextFinished' => 'Die Spülmaschine ist fertig. Laufzeit {dauer}.', 'TextRepeat' => 'Erinnerung: Die Spülmaschine ist seit {seit} fertig.'],
        5 => ['ApplianceName' => 'Kaffeemaschine', 'StartThreshold' => 500.0, 'StartDelay' => 5, 'StopThreshold' => 20.0, 'StopDelay' => 60, 'MinRunTime' => 1, 'SpikeTolerance' => 10, 'OffThreshold' => 0.5, 'OffDelay' => 60, 'AfterRunGuard' => 0, 'TextFinished' => 'Der Kaffee ist fertig.', 'TextRepeat' => 'Erinnerung: Der Kaffee ist seit {seit} fertig.'],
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
        $this->RegisterPropertyInteger('OffDelay', 60);
        $this->RegisterPropertyInteger('AfterRunGuard', 0);
        $this->RegisterPropertyInteger('PauseVariableID', 0);
        $this->RegisterPropertyBoolean('PauseInvert', false);

        // Ansage
        $this->RegisterPropertyString('Speakers', '[]');
        $this->RegisterPropertyInteger('AnnouncementMode', 0); // 0 = Sprachausgabe, 1 = Ankündigung (Gong)
        $this->RegisterPropertyBoolean('RestoreVolume', true);
        $this->RegisterPropertyString('TextFinished', 'Die Waschmaschine ist fertig. Laufzeit {dauer}.');
        $this->RegisterPropertyString('TextStart', '');
        $this->RegisterPropertyString('TextRepeat', 'Erinnerung: Die Waschmaschine ist seit {seit} fertig.');

        // Anwesenheit und Push
        $this->RegisterPropertyInteger('PresenceVariableID', 0);
        $this->RegisterPropertyBoolean('AlexaWhenAbsent', false);
        $this->RegisterPropertyInteger('PushInstanceID', 0);
        $this->RegisterPropertyInteger('PushMode', 1); // 0 = nie, 1 = nur bei Abwesenheit, 2 = immer

        // Überwachung
        $this->RegisterPropertyInteger('LongRunPercent', 200);
        $this->RegisterPropertyInteger('MaxRunMinutes', 0);
        $this->RegisterPropertyString('TextLongRun', 'Achtung: {name} läuft schon {dauer}. Das ist ungewöhnlich lang.');
        $this->RegisterPropertyInteger('UnreachVariableID', 0);
        $this->RegisterPropertyString('TextUnreach', 'Achtung: Die Messsteckdose für {name} ist nicht erreichbar.');

        // Steckdose nach Ende ausschalten
        $this->RegisterPropertyInteger('SwitchOffDelay', 5);

        // Statistik und Anzeige
        $this->RegisterPropertyBoolean('EnableArchive', true);
        $this->RegisterPropertyInteger('DisplayStyle', 0); // 0 = Tabelle, 1 = kompakt
        $this->RegisterPropertyInteger('LogSize', 10); // protokollierte Durchgänge, 0 = aus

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
        $this->RegisterAttributeInteger('OffSince', 0);
        $this->RegisterAttributeBoolean('LongRunWarned', false);
        $this->RegisterAttributeBoolean('SwitchedOffByModule', false);
        $this->RegisterAttributeString('StatPeriod', '');
        $this->RegisterAttributeString('RunLog', '[]');

        // Timer
        $this->RegisterTimer('CheckTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerCheck", "");');
        $this->RegisterTimer('RepeatTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerRepeat", "");');
        $this->RegisterTimer('RestoreTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerRestore", "");');
        $this->RegisterTimer('QuietTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerQuiet", "");');
        $this->RegisterTimer('AutoResetTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerAutoReset", "");');
        $this->RegisterTimer('SwitchOffTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerSwitchOff", "");');
        $this->RegisterTimer('StatTimer', 0, 'IPS_RequestAction($_IPS["TARGET"], "TimerStat", "");');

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
        $this->RegisterVariableInteger('Progress', 'Fortschritt', 'FMELD.Percent', 3);
        $this->RegisterVariableInteger('Remaining', 'Restzeit', 'FMELD.Minutes', 4);
        $this->RegisterVariableInteger('StartTime', 'Gestartet', '~UnixTimestamp', 5);
        $this->RegisterVariableInteger('ExpectedEnd', 'Voraussichtliches Ende', '~UnixTimestamp', 6);
        $this->RegisterVariableInteger('EndTime', 'Zuletzt fertig', '~UnixTimestamp', 7);
        $this->RegisterVariableFloat('Energy', 'Energie (Durchgang)', '~Electricity', 8);
        $this->RegisterVariableFloat('Cost', 'Kosten (Durchgang)', '~Euro', 9);
        $this->RegisterVariableInteger('Cycles', 'Anzahl Durchgänge', '', 10);
        $this->RegisterVariableString('Display', 'Anzeige', '~HTMLBox', 11);
        $announceIsNew = @IPS_GetObjectIDByIdent('AnnouncementsEnabled', $this->InstanceID) === false;
        $this->RegisterVariableBoolean('AnnouncementsEnabled', 'Ansagen aktiv', '~Switch', 12);
        $this->RegisterVariableInteger('Acknowledge', 'Quittieren', 'FMELD.Acknowledge', 13);
        $this->RegisterVariableBoolean('Paused', 'Erkennung pausiert', '~Switch', 14);
        $this->RegisterVariableBoolean('AutoSwitchOff', 'Steckdose nach Ende ausschalten', 'FMELD.SwitchOff', 15);
        $this->RegisterVariableInteger('CyclesMonth', 'Durchgänge (Monat)', '', 20);
        $this->RegisterVariableFloat('EnergyMonth', 'Energie (Monat)', '~Electricity', 21);
        $this->RegisterVariableFloat('CostMonth', 'Kosten (Monat)', '~Euro', 22);
        $this->RegisterVariableInteger('CyclesYear', 'Durchgänge (Jahr)', '', 23);
        $this->RegisterVariableFloat('EnergyYear', 'Energie (Jahr)', '~Electricity', 24);
        $this->RegisterVariableFloat('CostYear', 'Kosten (Jahr)', '~Euro', 25);
        $this->EnableAction('AnnouncementsEnabled');
        $this->EnableAction('Acknowledge');
        $this->EnableAction('Paused');
        $this->EnableAction('AutoSwitchOff');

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

        foreach (['EnergyVariableID', 'SwitchVariableID', 'DoorVariableID', 'PauseVariableID', 'PresenceVariableID', 'UnreachVariableID'] as $property) {
            $id = $this->ReadPropertyInteger($property);
            if ($id > 0 && IPS_VariableExists($id)) {
                $this->RegisterReference($id);
                if ($property !== 'EnergyVariableID' && $property !== 'PresenceVariableID') {
                    $this->RegisterMessage($id, VM_UPDATE);
                }
            }
        }
        foreach (['HMInstanceID', 'PushInstanceID'] as $property) {
            $id = $this->ReadPropertyInteger($property);
            if ($id > 0 && IPS_InstanceExists($id)) {
                $this->RegisterReference($id);
            }
        }
        $scriptID = $this->ReadPropertyInteger('ScriptID');
        if ($scriptID > 0 && IPS_ScriptExists($scriptID)) {
            $this->RegisterReference($scriptID);
        }
        foreach ($this->GetSpeakers(false) as $speaker) {
            if ($speaker['InstanceID'] > 0 && IPS_InstanceExists($speaker['InstanceID'])) {
                $this->RegisterReference($speaker['InstanceID']);
            }
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->StopAllTimers();
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        $this->RefreshInstanceStatus();
        $this->SetupArchive();
        $this->RollOverStatistics();
        $this->SetTimerInterval('StatTimer', 3600 * 1000);

        // Nach Änderungen und nach Neustart den aktuellen Wert neu bewerten
        $this->ProcessSample((float) GetValue($powerID));

        if ($this->GetValue('Status') === self::STATE_FINISHED) {
            $this->ScheduleFinishedTimers(false);
        }
        $this->UpdateDisplay();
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
        $value = $Data[0];

        if ($SenderID === $this->ReadPropertyInteger('DoorVariableID')) {
            if ($this->IsTruthy($value)) {
                $this->SendDebug('Tür', 'Tür geöffnet', 0);
                if ($this->GetValue('Status') === self::STATE_FINISHED) {
                    $this->Acknowledge();
                }
            }
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('PauseVariableID')) {
            $this->SendDebug('Pause', 'Externe Pause-Variable geändert: ' . json_encode($value), 0);
            $this->Reevaluate();
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('UnreachVariableID')) {
            $this->RefreshInstanceStatus();
            if ($this->IsTruthy($value)) {
                $this->LogMessage(sprintf('%s: Messaktor nicht erreichbar', $this->ReadPropertyString('ApplianceName')), KL_WARNING);
                $this->Notify($this->RenderText($this->ReadPropertyString('TextUnreach'), $this->BuildContext($this->Now(), $this->Now())), false);
            } else {
                $this->SendDebug('Erreichbarkeit', 'Messaktor wieder erreichbar', 0);
            }
            return;
        }

        if ($SenderID === $this->ReadPropertyInteger('SwitchVariableID')) {
            if ($this->IsTruthy($value)) {
                $this->SendDebug('Schalter', 'Steckdose eingeschaltet', 0);
                $this->WriteAttributeBoolean('SwitchedOffByModule', false);
                return;
            }
            if ($this->ReadAttributeBoolean('SwitchedOffByModule')) {
                $this->SendDebug('Schalter', 'Steckdose vom Fertigmelder ausgeschaltet, Fertigmeldung bleibt bestehen', 0);
                return;
            }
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
            case 'AutoSwitchOff':
                $this->SetValue($Ident, (bool) $Value);
                if ($Ident === 'AutoSwitchOff' && !$Value) {
                    $this->SetTimerInterval('SwitchOffTimer', 0);
                }
                break;
            case 'Paused':
                $this->SetValue('Paused', (bool) $Value);
                $this->Reevaluate();
                break;
            case 'Acknowledge':
                $this->Acknowledge();
                break;
            case 'TimerCheck':
                $this->Reevaluate();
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
            case 'TimerSwitchOff':
                $this->OnSwitchOffTimer();
                break;
            case 'TimerStat':
                $this->RollOverStatistics();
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
            $this->UpdateFormField($field, 'value', $value);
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

        $found = ['POWER' => 0, 'ENERGY_COUNTER' => 0, 'STATE' => 0, 'UNREACH' => 0];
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

        $this->UpdateFormField('PowerVariableID', 'value', $found['POWER']);
        $result = "Gefunden:\nLeistung: " . IPS_GetLocation($found['POWER']);
        if ($found['ENERGY_COUNTER'] > 0) {
            $this->UpdateFormField('EnergyVariableID', 'value', $found['ENERGY_COUNTER']);
            $this->UpdateFormField('EnergyUnit', 'value', 0);
            $result .= "\nEnergiezähler: " . IPS_GetLocation($found['ENERGY_COUNTER']);
        }
        if ($found['STATE'] > 0) {
            $this->UpdateFormField('SwitchVariableID', 'value', $found['STATE']);
            $result .= "\nSchaltzustand: " . IPS_GetLocation($found['STATE']);
        }
        if ($found['UNREACH'] > 0) {
            $this->UpdateFormField('UnreachVariableID', 'value', $found['UNREACH']);
            $result .= "\nErreichbarkeit: " . IPS_GetLocation($found['UNREACH']);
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

    /** Mit dem zuletzt gemeldeten Leistungswert neu bewerten (Prüf-Timer, Pause geändert). */
    private function Reevaluate(): void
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

        if ($this->IsPaused()) {
            // Erkennung angehalten: alle laufenden Prüfungen verwerfen, Status bleibt unverändert
            foreach (['AboveSince', 'BelowSince', 'SpikeSince', 'OffSince'] as $attribute) {
                $this->WriteAttributeInteger($attribute, 0);
            }
            if ($state === self::STATE_RUNNING) {
                $this->UpdateLiveValues($now);
            }
            $this->SetCheckTimer(false);
            return;
        }

        if ($state === self::STATE_RUNNING) {
            $this->EvaluateRunning($power, $now);
        } else {
            $this->EvaluateIdle($state, $power, $now);
        }

        $this->SetCheckTimer(
            $this->GetValue('Status') === self::STATE_RUNNING
            || $this->ReadAttributeInteger('AboveSince') > 0
            || $this->ReadAttributeInteger('OffSince') > 0
        );
    }

    private function SetCheckTimer(bool $needed): void
    {
        $interval = $needed ? self::CHECK_INTERVAL_MS : 0;
        if ($this->GetTimerInterval('CheckTimer') !== $interval) {
            $this->SetTimerInterval('CheckTimer', $interval);
        }
    }

    private function EvaluateIdle(int $state, float $power, int $now): void
    {
        if ($power >= $this->ReadPropertyFloat('StartThreshold')) {
            $this->WriteAttributeInteger('OffSince', 0);

            // Nachlaufschutz: nach "Fertig" kurze Anläufe (Knitterschutz) nicht als neuen Durchgang werten
            $guard = $this->ReadPropertyInteger('AfterRunGuard') * 60;
            if ($state === self::STATE_FINISHED && $guard > 0 && $now - $this->ReadAttributeInteger('FinishedAt') < $guard) {
                if ($this->ReadAttributeInteger('AboveSince') !== 0) {
                    $this->WriteAttributeInteger('AboveSince', 0);
                }
                $this->SendDebug('Erkennung', sprintf('Nachlaufschutz aktiv, %.1f W ignoriert', $power), 0);
                return;
            }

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

        // Wechsel nach "Aus" nur, wenn er auch ausgelöst werden kann
        $offPending = $isOff && (
            $state === self::STATE_READY
            || ($state === self::STATE_FINISHED && $this->ReadPropertyBoolean('ResetOnPowerOff') && !$this->ReadAttributeBoolean('SwitchedOffByModule'))
        );
        if (!$offPending) {
            $this->WriteAttributeInteger('OffSince', 0);
            if ($state === self::STATE_OFF && !$isOff) {
                $this->SetState(self::STATE_READY);
            }
            return;
        }

        $offSince = $this->ReadAttributeInteger('OffSince');
        if ($offSince === 0) {
            $offSince = $now;
            $this->WriteAttributeInteger('OffSince', $offSince);
        }
        if ($now - $offSince < $this->ReadPropertyInteger('OffDelay')) {
            return;
        }
        $this->WriteAttributeInteger('OffSince', 0);
        if ($state === self::STATE_FINISHED) {
            $this->SendDebug('Status', 'Gerät ausgeschaltet, Fertigmeldung automatisch quittiert', 0);
            $this->ResetToIdle(self::STATE_OFF);
        } else {
            $this->SetState(self::STATE_OFF);
        }
    }

    private function EvaluateRunning(float $power, int $now): void
    {
        $runStart = $this->ReadAttributeInteger('RunStart');
        $this->UpdateLiveValues($now);
        $this->CheckLongRun($now);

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

    /** Warnung, wenn ein Durchgang ungewöhnlich lange dauert (einmal je Durchgang). */
    private function CheckLongRun(int $now): void
    {
        if ($this->ReadAttributeBoolean('LongRunWarned')) {
            return;
        }
        $limit = $this->GetLongRunLimit();
        $elapsed = $now - $this->ReadAttributeInteger('RunStart');
        if ($limit <= 0 || $elapsed <= $limit) {
            return;
        }
        $this->WriteAttributeBoolean('LongRunWarned', true);
        $this->SendDebug('Überwachung', sprintf('Ungewöhnlich lange Laufzeit (%d min, Grenze %d min)', intdiv($elapsed, 60), intdiv($limit, 60)), 0);
        $context = $this->BuildContext($now, $now);
        $text = $this->RenderText($this->ReadPropertyString('TextLongRun'), $context);
        $this->Notify($text, false);
        $this->RunUserScript('LongRun', $text, $context);
    }

    /** Grenze in Sekunden: feste Maximaldauer oder Prozent der Durchschnittsdauer (ab 3 Durchgängen). */
    private function GetLongRunLimit(): int
    {
        $max = $this->ReadPropertyInteger('MaxRunMinutes');
        if ($max > 0) {
            return $max * 60;
        }
        $percent = $this->ReadPropertyInteger('LongRunPercent');
        $history = json_decode($this->ReadAttributeString('History'), true) ?: [];
        if ($percent <= 0 || count($history) < 3) {
            return 0;
        }
        return (int) round($this->GetAverageDuration() * $percent / 100);
    }

    private function StartRun(int $start, int $now): void
    {
        $this->StopReminders();
        $this->SetTimerInterval('AutoResetTimer', 0);
        $this->SetTimerInterval('SwitchOffTimer', 0);

        $this->WriteAttributeInteger('RunStart', $start);
        $this->WriteAttributeInteger('AboveSince', 0);
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->WriteAttributeInteger('OffSince', 0);
        $this->WriteAttributeBoolean('LongRunWarned', false);
        $this->WriteAttributeInteger('IntegratedUntil', $now);
        $this->WriteAttributeFloat('EnergyWh', $this->ReadAttributeFloat('LastPower') * ($now - $start) / 3600);
        $counter = $this->ReadCounter();
        $this->WriteAttributeFloat('CounterStart', $counter ?? -1.0);

        $average = $this->GetAverageDuration();
        $this->SetValue('StartTime', $start);
        $this->SetValue('ExpectedEnd', $average > 0 ? $start + $average : 0);
        $this->SetValue('Runtime', intdiv($now - $start, 60));
        $this->SetValue('Energy', 0.0);
        $this->SetValue('Cost', 0.0);
        $this->SetState(self::STATE_RUNNING);
        $this->UpdateLiveValues($now);

        $context = $this->BuildContext($now, $now);
        $this->SendDebug('Status', 'Programm gestartet', 0);
        $startText = trim($this->ReadPropertyString('TextStart'));
        if ($startText !== '') {
            $this->Notify($this->RenderText($startText, $context), true);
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
        $this->AddRunLog($context);
        $this->AddToStatistics($context['energy'], $context['cost']);

        $this->WriteAttributeInteger('FinishedAt', $end);
        $this->WriteAttributeInteger('RepeatCount', 0);
        $this->WriteAttributeInteger('BelowSince', 0);
        $this->WriteAttributeInteger('SpikeSince', 0);
        $this->SetState(self::STATE_FINISHED);

        $this->SendDebug('Status', sprintf('Programm fertig nach %d min, %.3f kWh', intdiv($context['duration'], 60), $context['energy']), 0);
        $text = $this->RenderText($this->ReadPropertyString('TextFinished'), $context);
        $this->Notify($text, true);
        $this->ScheduleFinishedTimers(true);
        $this->ScheduleSwitchOff();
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
        $this->SetTimerInterval('SwitchOffTimer', 0);
        foreach (['AboveSince', 'BelowSince', 'SpikeSince', 'OffSince'] as $attribute) {
            $this->WriteAttributeInteger($attribute, 0);
        }
        $this->SetValue('ExpectedEnd', 0);
        $this->SetTimerInterval('CheckTimer', 0);

        // Vom Fertigmelder ausgeschaltete Steckdose beim Quittieren wieder einschalten
        if ($this->ReadAttributeBoolean('SwitchedOffByModule')) {
            $this->WriteAttributeBoolean('SwitchedOffByModule', false);
            $this->SwitchSocket(true);
        }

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
        $this->UpdateDisplay();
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
        $this->UpdateDisplay();
    }

    // ------------------------------------------------------------------
    // Fortschritt und Anzeige
    // ------------------------------------------------------------------

    private function UpdateDisplay(): void
    {
        $state = (int) $this->GetValue('Status');
        $now = $this->Now();
        $progress = 0;
        $remaining = 0;
        if ($state === self::STATE_RUNNING) {
            $average = $this->GetAverageDuration();
            $elapsed = max(0, $now - $this->ReadAttributeInteger('RunStart'));
            if ($average > 0) {
                $progress = min(99, (int) floor($elapsed / $average * 100));
                $remaining = max(0, (int) ceil(($average - $elapsed) / 60));
            }
        } elseif ($state === self::STATE_FINISHED) {
            $progress = 100;
        }
        if ($this->GetValue('Progress') !== $progress) {
            $this->SetValue('Progress', $progress);
        }
        if ($this->GetValue('Remaining') !== $remaining) {
            $this->SetValue('Remaining', $remaining);
        }

        $html = $this->BuildDisplayHtml($state, $progress, $remaining);
        if ($this->GetValue('Display') !== $html) {
            $this->SetValue('Display', $html);
        }
    }

    private function BuildDisplayHtml(int $state, int $progress, int $remaining): string
    {
        if ($this->ReadPropertyInteger('DisplayStyle') === 1) {
            return $this->BuildCompactHtml($state, $progress, $remaining);
        }

        $labels = [self::STATE_OFF => 'Aus', self::STATE_READY => 'Bereit', self::STATE_RUNNING => 'Läuft', self::STATE_FINISHED => 'Fertig'];
        $colors = [self::STATE_OFF => '#808080', self::STATE_READY => '#2E86DE', self::STATE_RUNNING => '#F39C12', self::STATE_FINISHED => '#27AE60'];
        $color = $colors[$state] ?? '#808080';
        $label = ($labels[$state] ?? '') . ($this->GetValue('Paused') ? ' (pausiert)' : '');
        $kwh = function ($value): string {
            return number_format((float) $value, 2, ',', '.') . ' kWh';
        };
        $euro = function ($value): string {
            return number_format((float) $value, 2, ',', '.') . ' €';
        };
        $time = function (int $ts, bool $withDate = false): string {
            if ($ts <= 0) {
                return '–';
            }
            $sameDay = date('Y-m-d', $ts) === date('Y-m-d', $this->Now());
            return date(($withDate || !$sameDay) ? 'd.m. H:i' : 'H:i', $ts) . ' Uhr';
        };

        $rows = [];
        $rows[] = ['Status', '<span style="color:' . $color . ';font-weight:600">' . htmlspecialchars($label) . '</span>'];
        if ($state === self::STATE_RUNNING) {
            $rows[] = ['Gestartet', $time((int) $this->GetValue('StartTime'))];
            $rows[] = ['Laufzeit', (int) $this->GetValue('Runtime') . ' min'];
            if ((int) $this->GetValue('ExpectedEnd') > 0) {
                $bar = sprintf(
                    '<div style="display:flex;align-items:center;gap:8px"><div style="flex:1;height:8px;border-radius:4px;background:rgba(128,128,128,0.25);overflow:hidden">' .
                    '<div style="height:100%%;width:%d%%;background:%s"></div></div><span>%d %%</span></div>',
                    $progress,
                    $color,
                    $progress
                );
                $rows[] = ['Fortschritt', $bar];
                $rows[] = ['Restzeit', 'ca. ' . $remaining . ' min'];
                $rows[] = ['Voraussichtliches Ende', $time((int) $this->GetValue('ExpectedEnd'))];
            }
            $rows[] = ['Energie bisher', $kwh($this->GetValue('Energy'))];
            $rows[] = ['Kosten bisher', $euro($this->GetValue('Cost'))];
        } elseif ((int) $this->GetValue('EndTime') > 0) {
            $rows[] = [$state === self::STATE_FINISHED ? 'Fertig seit' : 'Zuletzt fertig', $time((int) $this->GetValue('EndTime'))];
            $rows[] = ['Laufzeit', (int) $this->GetValue('Runtime') . ' min'];
            $rows[] = ['Energie', $kwh($this->GetValue('Energy'))];
            $rows[] = ['Kosten', $euro($this->GetValue('Cost'))];
        }

        $cell = 'padding:4px 8px;border-bottom:1px solid rgba(128,128,128,0.2)';
        $html = '<div style="font-family:inherit">';
        $html .= '<div style="font-size:1.1em;font-weight:600;margin:0 0 4px 8px">' . htmlspecialchars($this->ReadPropertyString('ApplianceName')) . '</div>';
        $html .= '<table style="width:100%;border-collapse:collapse">';
        foreach ($rows as [$name, $value]) {
            $html .= '<tr><td style="' . $cell . ';opacity:0.75;white-space:nowrap">' . htmlspecialchars($name) . '</td>' .
                '<td style="' . $cell . ';text-align:right">' . $value . '</td></tr>';
        }
        $html .= '</table>';

        // Statistik
        $head = 'padding:4px 8px;text-align:right;opacity:0.75;font-weight:normal;border-bottom:1px solid rgba(128,128,128,0.4)';
        $html .= '<table style="width:100%;border-collapse:collapse;margin-top:10px">';
        $html .= '<tr><th style="' . $head . ';text-align:left">Statistik</th><th style="' . $head . '">Monat</th><th style="' . $head . '">Jahr</th><th style="' . $head . '">Gesamt</th></tr>';
        $stats = [
            ['Durchgänge', (string) $this->GetValue('CyclesMonth'), (string) $this->GetValue('CyclesYear'), (string) $this->GetValue('Cycles')],
            ['Energie', $kwh($this->GetValue('EnergyMonth')), $kwh($this->GetValue('EnergyYear')), ''],
            ['Kosten', $euro($this->GetValue('CostMonth')), $euro($this->GetValue('CostYear')), ''],
        ];
        $average = $this->GetAverageDuration();
        if ($average > 0) {
            $stats[] = ['Ø Laufzeit (letzte 5)', '', '', (int) round($average / 60) . ' min'];
        }
        foreach ($stats as $row) {
            $html .= '<tr><td style="' . $cell . ';opacity:0.75;white-space:nowrap">' . htmlspecialchars($row[0]) . '</td>';
            for ($i = 1; $i <= 3; $i++) {
                $html .= '<td style="' . $cell . ';text-align:right">' . htmlspecialchars($row[$i]) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</table>';

        // Protokoll der Durchgänge
        $log = $this->GetRunLog();
        if (count($log) > 0) {
            $html .= '<table style="width:100%;border-collapse:collapse;margin-top:10px">';
            $html .= '<tr><th style="' . $head . ';text-align:left">Datum</th><th style="' . $head . '">Start</th><th style="' . $head . '">Ende</th>' .
                '<th style="' . $head . '">Laufzeit</th><th style="' . $head . '">Energie</th><th style="' . $head . '">Kosten</th></tr>';
            foreach ($log as $entry) {
                $start = (int) ($entry['s'] ?? 0);
                $end = (int) ($entry['e'] ?? 0);
                $values = [
                    date('H:i', $start),
                    date('H:i', $end),
                    (int) round(max(0, $end - $start) / 60) . ' min',
                    $kwh($entry['k'] ?? 0),
                    $euro($entry['c'] ?? 0),
                ];
                $html .= '<tr><td style="' . $cell . ';opacity:0.75;white-space:nowrap">' . date('d.m.Y', $start) . '</td>';
                foreach ($values as $value) {
                    $html .= '<td style="' . $cell . ';text-align:right;white-space:nowrap">' . htmlspecialchars($value) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</table>';
        }
        return $html . '</div>';
    }

    private function BuildCompactHtml(int $state, int $progress, int $remaining): string

    {
        $labels = [self::STATE_OFF => 'Aus', self::STATE_READY => 'Bereit', self::STATE_RUNNING => 'Läuft', self::STATE_FINISHED => 'Fertig'];
        $colors = [self::STATE_OFF => '#808080', self::STATE_READY => '#2E86DE', self::STATE_RUNNING => '#F39C12', self::STATE_FINISHED => '#27AE60'];
        $name = htmlspecialchars($this->ReadPropertyString('ApplianceName'));
        $label = $labels[$state] ?? '';
        if ($this->GetValue('Paused')) {
            $label .= ' (pausiert)';
        }
        $energy = number_format((float) $this->GetValue('Energy'), 2, ',', '.');
        $cost = number_format((float) $this->GetValue('Cost'), 2, ',', '.');

        $details = '';
        if ($state === self::STATE_RUNNING) {
            $details = sprintf('Läuft seit %d min', (int) $this->GetValue('Runtime'));
            $expected = (int) $this->GetValue('ExpectedEnd');
            if ($expected > 0) {
                $details .= sprintf(' · noch ca. %d min · Ende ca. %s Uhr', $remaining, date('H:i', $expected));
            }
            $details .= sprintf(' · %s kWh', $energy);
        } elseif ($state === self::STATE_FINISHED) {
            $details = sprintf('Fertig seit %s Uhr · Laufzeit %d min · %s kWh · %s €', date('H:i', (int) $this->GetValue('EndTime')), (int) $this->GetValue('Runtime'), $energy, $cost);
        } elseif ((int) $this->GetValue('EndTime') > 0) {
            $details = sprintf('Zuletzt fertig %s · %s kWh · %s €', date('d.m. H:i', (int) $this->GetValue('EndTime')), $energy, $cost);
        }

        $bar = '';
        if ($state === self::STATE_RUNNING || $state === self::STATE_FINISHED) {
            $bar = sprintf(
                '<div style="height:8px;border-radius:4px;background:rgba(128,128,128,0.25);margin:6px 0;overflow:hidden">' .
                '<div style="height:100%%;width:%d%%;background:%s"></div></div>',
                $progress,
                $colors[$state]
            );
        }
        return sprintf(
            '<div style="font-family:inherit;padding:4px 2px">' .
            '<div style="display:flex;justify-content:space-between;align-items:baseline">' .
            '<span style="font-size:1.1em;font-weight:600">%s</span>' .
            '<span style="color:%s;font-weight:600">%s%s</span></div>%s' .
            '<div style="opacity:0.75;font-size:0.9em">%s</div></div>',
            $name,
            $colors[$state] ?? '#808080',
            htmlspecialchars($label),
            ($state === self::STATE_RUNNING && $progress > 0) ? ' · ' . $progress . ' %' : '',
            $bar,
            htmlspecialchars($details)
        );
    }

    // ------------------------------------------------------------------
    // Steckdose nach Ende ausschalten
    // ------------------------------------------------------------------

    private function ScheduleSwitchOff(): void
    {
        if (!$this->GetValue('AutoSwitchOff') || !$this->HasSwitchVariable()) {
            return;
        }
        $delay = max(0, $this->ReadPropertyInteger('SwitchOffDelay'));
        $this->SendDebug('Steckdose', sprintf('Ausschalten in %d min geplant', $delay), 0);
        $this->SetTimerInterval('SwitchOffTimer', max(1, $delay * 60) * 1000);
    }

    private function OnSwitchOffTimer(): void
    {
        $this->SetTimerInterval('SwitchOffTimer', 0);
        if ($this->GetValue('Status') !== self::STATE_FINISHED || !$this->GetValue('AutoSwitchOff')) {
            return;
        }
        // Sicherheit: nie ausschalten, wenn das Gerät gerade wieder Leistung zieht
        if ($this->ReadAttributeFloat('LastPower') >= $this->ReadPropertyFloat('StopThreshold')) {
            $this->SendDebug('Steckdose', 'Ausschalten abgebrochen, Gerät zieht noch Leistung', 0);
            return;
        }
        $this->WriteAttributeBoolean('SwitchedOffByModule', true);
        if (!$this->SwitchSocket(false)) {
            $this->WriteAttributeBoolean('SwitchedOffByModule', false);
        }
    }

    private function SwitchSocket(bool $on): bool
    {
        if (!$this->HasSwitchVariable()) {
            return false;
        }
        $id = $this->ReadPropertyInteger('SwitchVariableID');
        try {
            $result = @RequestAction($id, $on);
        } catch (Throwable $e) {
            $result = false;
            $this->LogMessage('Steckdose schalten fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
        }
        $this->SendDebug('Steckdose', ($on ? 'Einschalten' : 'Ausschalten') . ($result !== false ? ' OK' : ' FEHLER'), 0);
        return $result !== false;
    }

    private function HasSwitchVariable(): bool
    {
        $id = $this->ReadPropertyInteger('SwitchVariableID');
        return $id > 0 && IPS_VariableExists($id);
    }

    // ------------------------------------------------------------------
    // Statistik und Archiv
    // ------------------------------------------------------------------

    /** Monats-/Jahreswerte zurücksetzen, sobald ein neuer Monat bzw. ein neues Jahr beginnt. */
    private function RollOverStatistics(): void
    {
        $period = date('Y-m', $this->Now());
        $stored = $this->ReadAttributeString('StatPeriod');
        if ($stored === $period) {
            return;
        }
        if ($stored !== '') {
            $this->SetValue('CyclesMonth', 0);
            $this->SetValue('EnergyMonth', 0.0);
            $this->SetValue('CostMonth', 0.0);
            if (substr($stored, 0, 4) !== substr($period, 0, 4)) {
                $this->SetValue('CyclesYear', 0);
                $this->SetValue('EnergyYear', 0.0);
                $this->SetValue('CostYear', 0.0);
            }
            $this->SendDebug('Statistik', 'Neuer Zeitraum ' . $period, 0);
        }
        $this->WriteAttributeString('StatPeriod', $period);
    }

    private function AddToStatistics(float $energy, float $cost): void
    {
        $this->RollOverStatistics();
        foreach (['Month', 'Year'] as $suffix) {
            $this->SetValue('Cycles' . $suffix, $this->GetValue('Cycles' . $suffix) + 1);
            $this->SetValue('Energy' . $suffix, round($this->GetValue('Energy' . $suffix) + $energy, 3));
            $this->SetValue('Cost' . $suffix, round($this->GetValue('Cost' . $suffix) + $cost, 2));
        }
    }

    /** Archivierung der wichtigsten Variablen einschalten (wird nie automatisch ausgeschaltet). */
    private function SetupArchive(): void
    {
        if (!$this->ReadPropertyBoolean('EnableArchive')) {
            return;
        }
        $archives = IPS_GetInstanceListByModuleID(self::ARCHIVE_MODULE_ID);
        if (count($archives) === 0 || !function_exists('AC_SetLoggingStatus')) {
            return;
        }
        $archiveID = $archives[0];
        $changed = false;
        foreach (['Status', 'Runtime', 'Energy', 'Cost', 'Cycles', 'EnergyMonth', 'CostMonth', 'EnergyYear', 'CostYear'] as $ident) {
            $vid = $this->GetIDForIdent($ident);
            if (!AC_GetLoggingStatus($archiveID, $vid)) {
                AC_SetLoggingStatus($archiveID, $vid, true);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($archiveID);
        }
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
        $this->Notify($this->RenderText($this->ReadPropertyString('TextRepeat'), $context), false);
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
        if ($this->GetValue('AnnouncementsEnabled') && $this->AlexaAllowed()) {
            $this->SpeakNow($text);
        }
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
        foreach (['CheckTimer', 'RepeatTimer', 'RestoreTimer', 'QuietTimer', 'AutoResetTimer', 'SwitchOffTimer', 'StatTimer'] as $timer) {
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
    // Ausgabe: Alexa und Push
    // ------------------------------------------------------------------

    /**
     * Meldung ausgeben: Alexa (wenn jemand zu Hause ist oder auch bei Abwesenheit erlaubt)
     * und/oder Push-Nachricht (je nach Einstellung). Die Ruhezeit gilt nur für Alexa.
     *
     * @param bool $deferInQuietTime true = in der Ruhezeit je nach Einstellung nachholen, false = in der Ruhezeit nicht ansagen
     */
    private function Notify(string $text, bool $deferInQuietTime): void
    {
        $text = trim($text);
        if ($text === '') {
            return;
        }
        if (!$this->GetValue('AnnouncementsEnabled')) {
            $this->SendDebug('Meldung', 'Ansagen deaktiviert: ' . $text, 0);
            return;
        }

        $present = $this->IsPresent();
        $pushMode = $this->ReadPropertyInteger('PushMode');
        if ($pushMode === 2 || ($pushMode === 1 && !$present)) {
            $this->SendPush($text);
        }

        if (!$this->AlexaAllowed()) {
            $this->SendDebug('Ansage', 'Niemand zu Hause, keine Alexa-Ansage: ' . $text, 0);
            return;
        }
        $now = $this->Now();
        if ($this->IsQuietTime($now)) {
            if ($deferInQuietTime && $this->ReadPropertyInteger('QuietMode') === 1) {
                $this->WriteAttributeString('PendingText', $text);
                $this->SetTimerInterval('QuietTimer', $this->SecondsUntilQuietEnd($now) * 1000);
                $this->SendDebug('Ansage', 'Ruhezeit, wird nachgeholt: ' . $text, 0);
            } else {
                $this->SendDebug('Ansage', 'Ruhezeit, keine Ansage: ' . $text, 0);
            }
            return;
        }
        $this->SpeakNow($text);
    }

    private function AlexaAllowed(): bool
    {
        return $this->IsPresent() || $this->ReadPropertyBoolean('AlexaWhenAbsent');
    }

    /** Ohne Anwesenheitsvariable gilt immer: jemand ist zu Hause. */
    private function IsPresent(): bool
    {
        $id = $this->ReadPropertyInteger('PresenceVariableID');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return true;
        }
        return $this->IsTruthy(GetValue($id));
    }

    private function IsPaused(): bool
    {
        if ($this->GetValue('Paused')) {
            return true;
        }
        $id = $this->ReadPropertyInteger('PauseVariableID');
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return false;
        }
        return $this->IsTruthy(GetValue($id)) !== $this->ReadPropertyBoolean('PauseInvert');
    }

    /** Push-Nachricht an Kachel-Visualisierung (VISU_PostNotification) oder WebFront (WFC_PushNotification). */
    private function SendPush(string $text): bool
    {
        $id = $this->ReadPropertyInteger('PushInstanceID');
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return false;
        }
        $title = mb_substr($this->ReadPropertyString('ApplianceName'), 0, 32);
        $text = mb_substr($text, 0, 256);
        $isWebFront = IPS_GetInstance($id)['ModuleInfo']['ModuleID'] === self::WEBFRONT_MODULE_ID;
        $function = $isWebFront ? 'WFC_PushNotification' : 'VISU_PostNotification';
        if (!function_exists($function)) {
            $this->SendDebug('Push', $function . ' nicht verfügbar', 0);
            return false;
        }
        try {
            $result = $isWebFront ? WFC_PushNotification($id, $title, $text, '', 0) : VISU_PostNotification($id, $title, $text, 'Info', 0);
        } catch (Throwable $e) {
            $this->LogMessage('Push-Nachricht fehlgeschlagen: ' . $e->getMessage(), KL_WARNING);
            return false;
        }
        $this->SendDebug('Push', ($result !== false ? 'OK: ' : 'FEHLER: ') . $text, 0);
        return $result !== false;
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

    /** Protokoll der Durchgänge (neueste zuerst), Länge über "LogSize" einstellbar. */
    private function AddRunLog(array $context): void
    {
        $size = $this->ReadPropertyInteger('LogSize');
        if ($size <= 0) {
            return;
        }
        $log = json_decode($this->ReadAttributeString('RunLog'), true) ?: [];
        array_unshift($log, [
            's' => $context['start'],
            'e' => $context['end'],
            'k' => round($context['energy'], 3),
            'c' => round($context['cost'], 2),
        ]);
        $this->WriteAttributeString('RunLog', json_encode(array_slice($log, 0, $size)));
    }

    private function GetRunLog(): array
    {
        $size = $this->ReadPropertyInteger('LogSize');
        if ($size <= 0) {
            return [];
        }
        $log = json_decode($this->ReadAttributeString('RunLog'), true) ?: [];
        return array_slice($log, 0, $size);
    }

    /** Protokoll löschen. */
    public function ClearLog(): void
    {
        $this->WriteAttributeString('RunLog', '[]');
        $this->UpdateDisplay();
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
            'FM_PRESENT'  => $this->IsPresent() ? '1' : '0',
        ]);
    }

    // ------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------

    private function RefreshInstanceStatus(): void
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return;
        }
        $unreachID = $this->ReadPropertyInteger('UnreachVariableID');
        if ($unreachID > 0 && IPS_VariableExists($unreachID) && $this->IsTruthy(GetValue($unreachID))) {
            $status = self::STATUS_UNREACHABLE;
        } else {
            $status = $this->SpeakersValid() ? IS_ACTIVE : self::STATUS_INVALID_SPEAKER;
        }
        if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== $status) {
            $this->SetStatus($status);
        }
    }

    private function SpeakersValid(): bool
    {
        foreach ($this->GetSpeakers(false) as $speaker) {
            $id = $speaker['InstanceID'];
            if ($id <= 0 || !IPS_InstanceExists($id) || IPS_GetInstance($id)['ModuleInfo']['ModuleID'] !== self::ECHO_MODULE_ID) {
                return false;
            }
        }
        return true;
    }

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
        if (!IPS_VariableProfileExists('FMELD.Percent')) {
            IPS_CreateVariableProfile('FMELD.Percent', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('FMELD.Percent', 'Hourglass');
            IPS_SetVariableProfileText('FMELD.Percent', '', ' %');
            IPS_SetVariableProfileValues('FMELD.Percent', 0, 100, 1);
        }
        if (!IPS_VariableProfileExists('FMELD.SwitchOff')) {
            IPS_CreateVariableProfile('FMELD.SwitchOff', VARIABLETYPE_BOOLEAN);
            IPS_SetVariableProfileIcon('FMELD.SwitchOff', 'Plug');
            IPS_SetVariableProfileAssociation('FMELD.SwitchOff', 0, 'Nein, nicht ausschalten', '', 0x808080);
            IPS_SetVariableProfileAssociation('FMELD.SwitchOff', 1, 'Ja, ausschalten', '', 0x27AE60);
        }
        if (!IPS_VariableProfileExists('FMELD.Acknowledge')) {
            IPS_CreateVariableProfile('FMELD.Acknowledge', VARIABLETYPE_INTEGER);
            IPS_SetVariableProfileIcon('FMELD.Acknowledge', 'Ok');
            IPS_SetVariableProfileAssociation('FMELD.Acknowledge', 0, 'Quittieren', '', 0x27AE60);
        }
    }
}
