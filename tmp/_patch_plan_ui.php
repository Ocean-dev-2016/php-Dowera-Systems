<?php
$path = dirname(__DIR__) . '/pages/production.php';
$text = file_get_contents($path);

$startMarker = '                        <th style="min-width:280px;">Planning Stages</th>';
$endMarker = '<?php if (in_array(true, $canUpdatePlanning, true)): ?>';
$start = strpos($text, $startMarker);
$end = strpos($text, $endMarker);
if ($start === false || $end === false) {
    fwrite(STDERR, "markers not found start=$start end=$end\n");
    exit(1);
}

$newBlock = <<<'HTML'
                        <th style="min-width:320px;">Planning</th>
                        <th>Status</th>
                        <th class="text-end pe-4">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$orders): ?>
                        <tr>
                            <td colspan="11" class="text-center text-muted py-5">No production orders yet.</td>
                        </tr>
                    <?php else: ?>
                        <?php
                        // Excel-style owners (from client sheet)
                        $planOwners = [
                            'raw_material' => 'Tejas & Jyoti',
                            'hardware' => 'Sagar & Jyoti',
                        ];
                        foreach ($orders as $o):
                            $statusClass = match ($o['status']) {
                                'Pending' => 'bg-warning-subtle text-warning-emphasis',
                                'In Production' => 'bg-primary-subtle text-primary-emphasis',
                                'Completed' => 'bg-success-subtle text-success-emphasis',
                                default => 'bg-secondary-subtle text-secondary-emphasis'
                            };
                            $leadDisplay = trim((string) ($o['lead_name'] ?: ($o['customer_name'] ?? ''))) ?: '—';
                            $createdBy = trim((string) ($o['created_by_name'] ?? '')) ?: trim((string) ($o['created_by_username'] ?? '')) ?: '—';

                            $planCells = [
                                'raw_material' => [
                                    'status' => trim((string) ($o['raw_material_status_name'] ?? '')) ?: '',
                                    'status_id' => (int) ($o['raw_material_status_id'] ?? 0),
                                    'by' => trim((string) ($o['raw_material_updated_by_name'] ?? '')) ?: trim((string) ($o['raw_material_updated_by_username'] ?? '')),
                                    'at' => !empty($o['raw_material_updated_at']) ? date('d M Y, h:i A', strtotime($o['raw_material_updated_at'])) : '',
                                ],
                                'hardware' => [
                                    'status' => trim((string) ($o['hardware_status_name'] ?? '')) ?: '',
                                    'status_id' => (int) ($o['hardware_status_id'] ?? 0),
                                    'by' => trim((string) ($o['hardware_updated_by_name'] ?? '')) ?: trim((string) ($o['hardware_updated_by_username'] ?? '')),
                                    'at' => !empty($o['hardware_updated_at']) ? date('d M Y, h:i A', strtotime($o['hardware_updated_at'])) : '',
                                ],
                            ];
                        ?>
                            <tr>
                                <td class="ps-4 fw-medium"><?= htmlspecialchars($o['project_name']) ?></td>
                                <td class="fw-bold text-primary"><?= htmlspecialchars($o['project_no']) ?></td>
                                <td><?= (int) $o['total_window_qty'] ?></td>
                                <td><?= htmlspecialchars($leadDisplay) ?></td>
                                <td><?= htmlspecialchars($o['coating_shade_name'] ?? '—') ?></td>
                                <td class="text-muted small"><?= !empty($o['start_date']) ? date('d M Y', strtotime($o['start_date'])) : '—' ?></td>
                                <td class="text-muted small"><?= !empty($o['dispatch_date']) ? date('d M Y', strtotime($o['dispatch_date'])) : '—' ?></td>
                                <td class="small fw-medium"><?= htmlspecialchars($createdBy) ?></td>
                                <td>
                                    <div class="xl-plan-grid">
                                        <?php foreach ($planCells as $ptype => $pc):
                                            $stageLabel = $planningColumns[$ptype] ?? $ptype;
                                            $ownerLabel = $planOwners[$ptype] ?? '';
                                            $statuses = $planningStatusesByType[$ptype] ?? [];
                                            $canUpd = !empty($canUpdatePlanning[$ptype]);
                                        ?>
                                        <div class="xl-plan-cell">
                                            <div class="xl-plan-who"><?= htmlspecialchars($ownerLabel) ?></div>
                                            <div class="xl-plan-stage"><?= htmlspecialchars($stageLabel) ?></div>
                                            <div class="xl-plan-body">
                                                <?php if ($canUpd): ?>
                                                    <form method="POST" class="xl-plan-form">
                                                        <input type="hidden" name="action" value="update_planning">
                                                        <input type="hidden" name="planning_type" value="<?= htmlspecialchars($ptype) ?>">
                                                        <input type="hidden" name="production_order_id" value="<?= (int) $o['id'] ?>">
                                                        <select name="status_id" class="xl-plan-select" onchange="if(this.value) this.form.submit();" title="Select status">
                                                            <option value="">— Select —</option>
                                                            <?php foreach ($statuses as $st): ?>
                                                                <option value="<?= (int) $st['id'] ?>" <?= ((int) $st['id'] === (int) $pc['status_id']) ? 'selected' : '' ?>>
                                                                    <?= htmlspecialchars($st['status_name']) ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </form>
                                                <?php else: ?>
                                                    <div class="xl-plan-value<?= $pc['status'] !== '' ? ' is-set' : '' ?>">
                                                        <?= $pc['status'] !== '' ? htmlspecialchars($pc['status']) : '—' ?>
                                                    </div>
                                                <?php endif; ?>
                                                <div class="xl-plan-foot">
                                                    <?php if ($isAdminView && $pc['by'] !== ''): ?>
                                                        <span class="xl-plan-by">by <strong><?= htmlspecialchars($pc['by']) ?></strong><?php if ($pc['at'] !== ''): ?> · <?= htmlspecialchars($pc['at']) ?><?php endif; ?></span>
                                                    <?php else: ?>
                                                        <span></span>
                                                    <?php endif; ?>
                                                    <?php if ($isAdminView): ?>
                                                        <button type="button" class="xl-plan-hist"
                                                                title="History"
                                                                onclick="openPlanningHistory(<?= (int) $o['id'] ?>, '<?= htmlspecialchars($o['project_no'], ENT_QUOTES) ?>', '<?= htmlspecialchars($ptype, ENT_QUOTES) ?>', '<?= htmlspecialchars($stageLabel, ENT_QUOTES) ?>')">
                                                            <i class="bi bi-clock-history"></i>
                                                        </button>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </td>
                                <td><span class="badge rounded-pill <?= $statusClass ?>"><?= htmlspecialchars($o['status']) ?></span></td>
                                <td class="text-end pe-4">
                                    <?php if ($canEdit): ?>
                                    <a href="<?= BASE_URL ?>pages/production_order_create.php?id=<?= (int) $o['id'] ?>" class="btn btn-sm btn-light border" title="Edit">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                    <form method="POST" class="d-inline" onsubmit="return confirm('Delete this production order?');">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $o['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-light border text-danger" title="Delete">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<style>
/* Excel-like planning cells */
.xl-plan-grid {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    min-width: 300px;
}
.xl-plan-cell {
    width: 148px;
    border: 1.5px solid #1f2937;
    background: #fff;
    overflow: hidden;
    flex-shrink: 0;
}
.xl-plan-who {
    background: #fff;
    border-bottom: 1.5px solid #1f2937;
    text-align: center;
    font-size: 11px;
    font-weight: 700;
    color: #111;
    padding: 5px 6px;
    line-height: 1.2;
}
.xl-plan-stage {
    background: #fce4d6;
    border-bottom: 1.5px solid #1f2937;
    text-align: center;
    font-size: 11px;
    font-weight: 700;
    color: #111;
    padding: 8px 6px;
    line-height: 1.25;
    min-height: 42px;
    display: flex;
    align-items: center;
    justify-content: center;
}
.xl-plan-body {
    padding: 6px;
    background: #fff;
}
.xl-plan-form { margin: 0; }
.xl-plan-select {
    width: 100%;
    border: 1px solid #9ca3af;
    background: #fff;
    font-size: 11px;
    font-weight: 600;
    color: #111;
    padding: 4px 2px;
    line-height: 1.3;
}
.xl-plan-select:focus {
    outline: 2px solid #2563eb;
    outline-offset: 0;
}
.xl-plan-value {
    width: 100%;
    border: 1px solid #d1d5db;
    background: #f9fafb;
    font-size: 11px;
    font-weight: 600;
    color: #9ca3af;
    padding: 5px 6px;
    text-align: center;
    min-height: 28px;
}
.xl-plan-value.is-set { color: #111; background: #fff; }
.xl-plan-foot {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 4px;
    margin-top: 4px;
    min-height: 16px;
}
.xl-plan-by {
    font-size: 9px;
    color: #6b7280;
    line-height: 1.25;
}
.xl-plan-by strong { color: #111; }
.xl-plan-hist {
    border: 0;
    background: transparent;
    color: #64748b;
    padding: 0;
    line-height: 1;
    font-size: 12px;
}
.xl-plan-hist:hover { color: #0f172a; }
</style>

HTML;

$text = substr($text, 0, $start) . $newBlock . substr($text, $end);
file_put_contents($path, $text);
echo "patched ok\n";
