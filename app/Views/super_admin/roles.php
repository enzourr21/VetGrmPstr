<?php require __DIR__ . '/_nav.php'; ?>

<div class="page-header">
  <div>
    <span class="section-kicker">Access Control Architecture</span>
    <h1>Roles &amp; Permissions</h1>
    <p class="muted">System-wide RBAC visibility showing global System Administrator authority versus business-unit-scoped employee roles and permissions.</p>
  </div>
</div>

<!-- Hierarchy Distinction Card -->
<div class="grid-2" style="margin-bottom: 2rem;">
  <article class="card">
    <span class="meta-label">Global Scope</span>
    <h3 style="margin-top: 0.5rem;">System Administrator</h3>
    <p class="muted">
      Global system-wide administrative identity (not assigned through business-unit <code>account_role</code> records). Retains unrestricted access across all Business Units, administrative dashboards, employee/role management, attendance approvals, and interface switching without requiring an employee or unit assignment.
    </p>
  </article>
  <article class="card">
    <span class="meta-label">Business-Unit Scope</span>
    <h3 style="margin-top: 0.5rem;">Business Managers &amp; Operational Staff</h3>
    <p class="muted">
      Assigned through <code>account_role</code> scoped to a specific <code>business_unit_id</code> (Pet Store, Veterinary Clinic, or Grooming Services). Business Managers and operational staff are strictly isolated to their assigned unit(s) and cannot assume global System Administrator authority.
    </p>
  </article>
</div>

<!-- System Roles Table -->
<section style="margin-bottom: 2.5rem;">
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>System Role Definitions</h2>
      <p class="muted">Permission bundles and active assignment counts across the platform.</p>
    </div>
  </div>
  <table>
    <thead>
      <tr>
        <th>Role Name</th>
        <th>Scope</th>
        <th>Description</th>
        <th>Attached Permissions</th>
        <th class="right">Assignments</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($roles as $r): ?>
        <tr>
          <td><strong><code><?= e($r['role_name']) ?></code></strong></td>
          <td>
            <span class="meta-label">Per Business Unit</span>
          </td>
          <td><?= e($r['description']) ?></td>
          <td class="caption"><code><?= e($r['permissions'] ?: 'None') ?></code></td>
          <td class="right tabular"><?= (int)$r['assigned_count'] ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>

<!-- Permission Catalog -->
<section>
  <div class="section-header" style="margin-top: 0;">
    <div>
      <h2>Permission Catalog</h2>
      <p class="muted">Granular backend capability codes enforced across controllers.</p>
    </div>
  </div>
  <table>
    <thead>
      <tr>
        <th>Permission Code</th>
        <th>Description</th>
        <th>Granted To Roles</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($permissions as $p): ?>
        <tr>
          <td><code><?= e($p['permission_code']) ?></code></td>
          <td><?= e($p['description']) ?></td>
          <td class="caption"><code><?= e($p['granted_to_roles'] ?: 'None') ?></code></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</section>

