/**
 * XP Submodule Test Runner
 */

import { harness } from '../../xophz-compass/tests/harness/test-framework.mjs';
import './doit-mount.test.mjs';
import './xp-pro-buy.test.mjs';
import './xp-pro-product.test.mjs';
import './xp-pro-ai.test.mjs';
import './family-rules.test.mjs';
import './family-event-rules.test.mjs';
import './family-two-phone-events.test.mjs';
import './family-schema.test.mjs';
import './family-records.test.mjs';
import './family-turn.test.mjs';
import './family-pro.test.mjs';
import './town-hall-membership.test.mjs';
import './bootstrap-guard.test.mjs';
import './commerce-math.test.mjs';
import './commerce-bridge.test.mjs';
import './commerce-redemption.test.mjs';
import './triggers-referrals.test.mjs';
import './catalog-rest.test.mjs';
import './goals-actions-verticals.test.mjs';
import './forge-party-link.test.mjs';
import './sprint-access-invites.test.mjs';
import './sprint-access-gaps.test.mjs';
import './hog-rewards.test.mjs';
import './quest-acceptance.test.mjs';
import './ledger-confirmation.test.mjs';
import './pact-chronicle.test.mjs';
import './pact-terms.test.mjs';
import './pact-seats.test.mjs';
import './pact-seals.test.mjs';
import './pact-proof-disputes.test.mjs';
import './pact-ending.test.mjs';
import './pact-api.test.mjs';
import './pact-handshake.test.mjs';
import './pact-safety.test.mjs';
import './party-privacy.test.mjs';
import './party-code-rotation.test.mjs';
import './party-rewards.test.mjs';
import './party-sprint-milestones.test.mjs';
import './public-name.test.mjs';
import './public-handle.test.mjs';

const results = await harness.run();
if (results.failed > 0) {
  for (const f of results.failures) {
    console.error(`FAIL ${f.suiteName} > ${f.testName}\n${f.error.split('\n').slice(0, 3).join('\n')}`);
  }
  console.error(`XP Tests FAILED: ${results.failed} failed, ${results.passed} passed.`);
  process.exit(1);
} else {
  console.log(`XP Tests PASSED: ${results.passed} passed.`);
  process.exit(0);
}
