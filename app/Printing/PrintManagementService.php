<?php

declare(strict_types=1);

namespace App\Printing;

use PDO;
use RuntimeException;

final class PrintManagementService
{
    private const DEFAULT_SETTINGS = [
        'printing_enabled' => '0',
        'printing_superadmin_enabled' => '1',
        'printing_mitra_enabled' => '0',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    public function settings(): array
    {
        $settings = self::DEFAULT_SETTINGS;
        $rows = $this->db->query(
            "SELECT setting_key, setting_value FROM app_settings
             WHERE setting_key IN ('printing_enabled', 'printing_superadmin_enabled', 'printing_mitra_enabled')"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($rows as $key => $value) {
            if (array_key_exists($key, $settings)) $settings[$key] = $value === '1' ? '1' : '0';
        }
        return $settings;
    }

    public function saveSettings(bool $enabled, bool $superadminEnabled, bool $mitraEnabled, int $actorId): void
    {
        if ($actorId < 1) throw new RuntimeException('Pengguna tidak valid.');
        $values = [
            'printing_enabled' => $enabled ? '1' : '0',
            'printing_superadmin_enabled' => $superadminEnabled ? '1' : '0',
            'printing_mitra_enabled' => $mitraEnabled ? '1' : '0',
        ];
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO app_settings (setting_key, setting_value, updated_by)
                 VALUES (:key, :value, :actor)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
            );
            foreach ($values as $key => $value) {
                $statement->execute(['key' => $key, 'value' => $value, 'actor' => $actorId]);
            }
            $this->db->commit();
        } catch (\Throwable $exception) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $exception;
        }
    }

    public function template(): array
    {
        $row = $this->db->query(
            "SELECT id, template_key, display_name, page_size, orientation, header_text,
                footer_text, show_summary, show_details, is_active
             FROM print_templates WHERE template_key = 'sales_summary' LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Template laporan belum tersedia.');
        return $row;
    }

    public function saveTemplate(
        string $displayName,
        string $pageSize,
        string $orientation,
        string $headerText,
        string $footerText,
        bool $showSummary,
        bool $showDetails,
        int $actorId
    ): void {
        $displayName = trim($displayName);
        $headerText = trim($headerText);
        $footerText = trim($footerText);
        if ($actorId < 1 || $displayName === '' || mb_strlen($displayName) > 150 ||
            $headerText === '' || mb_strlen($headerText) > 180 || mb_strlen($footerText) > 255) {
            throw new RuntimeException('Pengaturan template tidak valid.');
        }
        if (!in_array($pageSize, ['A4', 'LETTER'], true) ||
            !in_array($orientation, ['portrait', 'landscape'], true)) {
            throw new RuntimeException('Ukuran atau orientasi kertas tidak valid.');
        }
        $query = $this->db->prepare(
            "UPDATE print_templates SET display_name = :name, page_size = :page_size,
                orientation = :orientation, header_text = :header, footer_text = :footer,
                show_summary = :summary, show_details = :details, is_active = 1, updated_by = :actor
             WHERE template_key = 'sales_summary'"
        );
        $query->execute([
            'name' => $displayName, 'page_size' => $pageSize, 'orientation' => $orientation,
            'header' => $headerText, 'footer' => $footerText, 'summary' => $showSummary ? 1 : 0,
            'details' => $showDetails ? 1 : 0, 'actor' => $actorId,
        ]);
        if ($query->rowCount() !== 1) {
            $exists = $this->db->query("SELECT 1 FROM print_templates WHERE template_key = 'sales_summary'")->fetchColumn();
            if ($exists === false) throw new RuntimeException('Template laporan belum tersedia.');
        }
    }

    public function canPrint(array $settings, bool $isSuperadmin): bool
    {
        if (($settings['printing_enabled'] ?? '0') !== '1') return false;
        $key = $isSuperadmin ? 'printing_superadmin_enabled' : 'printing_mitra_enabled';
        return ($settings[$key] ?? '0') === '1';
    }
}
