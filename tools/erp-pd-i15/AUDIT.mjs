#!/usr/bin/env node
// ERP-PD-FIX-V1-I15: offline/read-only release gate. Never calls API, artisan, or DB.
import fs from 'node:fs'
import path from 'node:path'
import crypto from 'node:crypto'
import { fileURLToPath, pathToFileURL } from 'node:url'

const currentFile = fileURLToPath(import.meta.url)
const currentDir = path.dirname(currentFile)
const sha = buffer => crypto.createHash('sha256').update(buffer).digest('hex')
const digest = filename => fs.existsSync(filename) ? sha(fs.readFileSync(filename)) : null

export function inspectLedger(ledger) {
  const problems = []
  const seen = new Set()
  if (ledger?.contract !== 'ERP-PD-FIX-V1-I15-LEDGER' || !Array.isArray(ledger.files)) {
    return ['LEDGER_INVALID']
  }
  for (const file of ledger.files) {
    if (!file.path || file.path.startsWith('/') || file.path.includes('..') || seen.has(file.path)) {
      problems.push(`LEDGER_PATH:${file.path}`)
      continue
    }
    seen.add(file.path)
    if (!Array.isArray(file.history) || !file.history.length) {
      problems.push(`LEDGER_HISTORY:${file.path}`)
      continue
    }
    for (let i = 0; i < file.history.length; i++) {
      const step = file.history[i]
      if (!/^I\d{2}$/.test(step.iteration) || !/^[a-f0-9]{64}$/.test(step.after)) {
        problems.push(`LEDGER_SHA:${file.path}`)
      }
      if (i && step.before !== file.history[i - 1].after) {
        problems.push(`LEDGER_CHAIN:${file.path}:${step.iteration}`)
      }
    }
    if (file.expected !== file.history.at(-1).after) problems.push(`LEDGER_LATEST:${file.path}`)
  }
  const overlaps = ledger.files.filter(f => f.history.length > 1)
  if (overlaps.length !== 1
    || overlaps[0].path !== 'backend/app/Console/Commands/ErpPdFixV1I04FinanceReviewerGuardCommand.php'
    || overlaps[0].history.map(h => h.iteration).join('>') !== 'I04>I07') {
    problems.push('LEDGER_OVERLAPS_UNKNOWN')
  }
  if (new Set(ledger.files.flatMap(f => f.history.map(h => h.iteration))).size !== 14) {
    problems.push('LEDGER_ITERATION_COVERAGE')
  }
  return problems
}

function criterion(target, name, filename, tokens, forbid = []) {
  const full = path.join(target, filename)
  if (!fs.existsSync(full)) return { name, status: 'FAIL', evidence: `MISSING ${filename}` }
  const source = fs.readFileSync(full, 'utf8')
  const absent = tokens.filter(token => !source.includes(token))
  const forbidden = forbid.filter(token => source.includes(token))
  return { name, status: absent.length || forbidden.length ? 'FAIL' : 'PASS',
    evidence: absent.length || forbidden.length ? `Absent: ${absent.join(', ')}; forbidden: ${forbidden.join(', ')}` : filename }
}

export async function runAudit(target, ledger) {
  const checks = []
  const issues = inspectLedger(ledger)
  checks.push({ name: 'contract_chain_I01_I14', status: issues.length ? 'FAIL' : 'PASS', evidence: issues.length ? issues.join('; ') : '14 iterations; I04 > I07 overlay permitted' })
  const fileStatus = { present: 0, missing: 0, drift: 0, older: 0 }
  const mismatches = []
  for (const file of ledger.files || []) {
    const actual = digest(path.join(target, file.path))
    const status = actual === file.expected ? 'present' : actual === null ? 'missing'
      : file.history.some(h => h.after === actual) ? 'older' : 'drift'
    fileStatus[status]++
    if (status !== 'present') mismatches.push({ path: file.path, state: status,
      last_patch: file.history.at(-1)?.iteration, current_sha256: actual })
  }
  checks.push({ name: 'source_fingerprint_all_patches', status: mismatches.length ? 'FAIL' : 'PASS',
    evidence: `${fileStatus.present}/${ledger.files.length} verified; missing=${fileStatus.missing}, older=${fileStatus.older}, drift=${fileStatus.drift}` })

  const purchasing = 'frontend - Backoffice/src/modules/purchasing'
  const v2 = 'frontend - Backoffice/src/modules/purchasing-v2'
  checks.push(criterion(target, 'purchasing_prv2_route', `${purchasing}/route-modules/03-fund-request.js`,
    ['ErpPdFixV1I12Prv2FundRequestPage', "path: 'purchasing/fund-requests'", 'component: ErpPdFixV1I12Prv2FundRequestPage']))
  checks.push(criterion(target, 'ga_modal_routes', `${v2}/i15Routes.js`,
    ['ErpPdFixV1I13GaModalPage.vue', 'purchasing-v2-i15-ga-queue', 'purchasing-v2-i15-requester-confirm']))
  checks.push(criterion(target, 'finance_reviewer_modal_route', `${v2}/i07Routes.js`,
    ['ErpPdFixV1I14FinanceReviewerModalPage.vue', 'finance-reviewer']))
  checks.push(criterion(target, 'finance_approver_modal_route', `${v2}/i08Routes.js`,
    ['ErpPdFixV1I14FinanceApproverModalPage.vue', 'finance-approver', 'finance-rework']))
  checks.push(criterion(target, 'finance_private_blob_preview', `${v2}/components/ErpPdFixV1I14SecurePreview.vue`,
    ['i14AuthenticatedBlob', 'URL.createObjectURL', 'URL.revokeObjectURL', '<iframe', '<img'],
    ['window.open(', 'v-html']))
  checks.push(criterion(target, 'i11_handoff_readonly_command',
    'backend/app/Console/Commands/ErpPdFixV1I11HandoffMatrixAuditCommand.php',
    ['erp-pd:i11-handoff-matrix-audit', 'strict']))
  checks.push(criterion(target, 'i09_guard_preflight',
    'backend/app/Console/Commands/ErpPdFixV1I09RolePivotGuardCommand.php',
    ['erp-pd:i09-role-guard']))

  // Executable smoke probes against installed pure .mjs modules: no DB, no HTTP, no mutation.
  let probeResult = 'NOT_RUN'
  try {
    const [m12, m13, m14] = await Promise.all([
      import(pathToFileURL(path.join(target, purchasing, 'lib/i12Prv2Table.mjs')).href),
      import(pathToFileURL(path.join(target, v2, 'i13ModalAmounts.mjs')).href),
      import(pathToFileURL(path.join(target, v2, 'i14FinanceDocument.mjs')).href),
    ])
    const id = '01ARZ3NDEKTSV4RRFFQ69G5FAV'
    const a = m13.i13LinePreview('2', '1250.55')
    const b = m14.i14TotalItems([{ estimated_total: '1250.55' }, { estimated_total: '0.45' }])
    const c = m12.i12Money(null)
    const d = m14.i14Endpoint('REVIEWER', id, 'PR')
    const bad = m14.i14Endpoint('REVIEWER', '../legacy', 'PR')
    const pdf = await m14.i14PreviewBlob(new Blob(['%PDF-1.7\nOK'], { type: 'application/pdf' }), 'PR')
    let denied = false
    try { await m14.i14PreviewBlob(new Blob(['<html>bad</html>'], { type: 'text/html' }), 'PR') }
    catch { denied = true }
    if (a !== '2501.10' || b !== '1251.00' || c !== 'Belum costing'
      || d !== `/purchasing-v2/i07/finance/requests/${id}/pr.pdf`
      || bad !== '' || pdf.kind !== 'pdf' || !denied) throw new Error('amount/preview regression')
    probeResult = 'PASS'
  } catch (error) { probeResult = `FAIL: ${error.message}` }
  checks.push({ name: 'installed_modules_amount_preview_smoke', status: probeResult === 'PASS' ? 'PASS' : 'FAIL', evidence: probeResult })

  const pendingGates = [
    { gate: 'PHP_LINT_AND_VUE_BUILD', proof: 'php -l command I09/I11 + php artisan route:list, npm run build from frontend - Backoffice' },
    { gate: 'ROLE_MATRIX_SPATIE', proof: 'I09 preflight reviewer+approver, I02 Matrix/Spatie parity per akun after explicit role reconciliation' },
    { gate: 'APPROVAL_GA_AND_DIRECT', proof: 'I11 --request for one ASSET/SERVICE GA + one non-GA PENGAJUAN + one REIMBURSE; task/events/feature flags' },
    { gate: 'REVIEWER_APPROVER_PURCHASING', proof: 'Authorized GET queue/detail for Finance Reviewer, Approver, Purchasing I12 for the same request' },
    { gate: 'HTTP_AUTHZ_NEGATIVE', proof: 'Sanctum 200/403 per account, cross-PT, no-View/no-Process, SoD, invalid/mismatched attachment ownership' },
    { gate: 'BROWSER_MODAL_PREVIEW', proof: 'Playwright/manual XAMPP: Chamber, GA, Finance Reviewer/Approver, Purchasing; desktop/mobile; amount/totals; PDF/image Blob preview + fallback' },
    { gate: 'GA_POLICY_DECISION', proof: 'Confirm EXECUTIVE/GA vs GA/GENERAL_AFFAIR role contract; GA feature flag and PT server scope' },
  ]
  const knownGaps = [
    { code: 'I13_CHAMBER_GA_UNIVERSAL_PREVIEW', status: 'CONFIRMED_SOURCE_GAP',
      detail: 'I14 private Blob preview was integrated for Finance stages; I13 Chamber/GA pages have not been retrofitted for all private attachments. Must fix or obtain explicit scoped acceptance.' },
    { code: 'GA_ROLE_AND_FLAG', status: 'POLICY_AND_RUNTIME_REVIEW',
      detail: 'Baseline GA gate accepts GA/GENERAL_AFFAIR, not automatically EXECUTIVE/GA; GA feature flag default OFF. Verify active config and business policy.' },
    { code: 'PT_SERVER_SCOPE', status: 'SERVER_AUTH_REVIEW',
      detail: 'Backend PT authorization still depends on server HR assignment/resolver; Pinia PT is presentation state only.' },
  ]
  const failed = checks.filter(c => c.status === 'FAIL')
  return { contract: 'ERP-PD-FIX-V1-I15', mode: 'READ_ONLY_SOURCE_AUDIT',
    code_status: failed.length ? 'FAIL' : 'PASS', production_readiness: 'NO_GO',
    readiness_reason: failed.length ? 'SOURCE_DRIFT_OR_REGRESSION' : 'KNOWN_GAPS_AND_RUNTIME_UNVERIFIED',
    checked_files: fileStatus, checks, mismatches, known_gaps: knownGaps, pending_runtime_gates: pendingGates,
    database_writes: 0, http_requests: 0 }
}

async function main() {
  const args = process.argv.slice(2)
  if (!args.length || args.includes('--help')) {
    console.log('Usage: node AUDIT.mjs "C:\\xampp\\htdocs\\pos-jaya" [--strict] [--json]')
    return
  }
  const target = path.resolve(args.find(x => !x.startsWith('--')) || '.')
  if (!fs.existsSync(path.join(target, 'backend', 'artisan'))) throw new Error('TARGET bukan root POS (backend/artisan hilang)')
  const ledger = JSON.parse(fs.readFileSync(path.join(currentDir, 'contracts.json'), 'utf8'))
  const result = await runAudit(target, ledger)
  if (args.includes('--json')) console.log(JSON.stringify(result, null, 2))
  else {
    for (const check of result.checks) console.log(`${check.status.padEnd(4)} ${check.name}: ${check.evidence}`)
    for (const item of result.mismatches) console.log(`DRIFT ${item.state} ${item.path}`)
    console.log(`\n${result.code_status}: code gate; ${result.production_readiness}: production (runtime pending)`)
    for (const gap of result.known_gaps) console.log(`KNOWN_GAP ${gap.code}: ${gap.status}`)
    for (const gate of result.pending_runtime_gates) console.log(`PENDING ${gate.gate}`)
  }
  if (args.includes('--strict') && (result.code_status !== 'PASS' || result.production_readiness !== 'GO')) process.exitCode = 2
  else if (result.code_status !== 'PASS') process.exitCode = 1
}

if (process.argv[1] && path.resolve(process.argv[1]) === path.resolve(currentFile)) {
  main().catch(error => { console.error(`I15 SAFE STOP: ${error.message}`); process.exitCode = 1 })
}
