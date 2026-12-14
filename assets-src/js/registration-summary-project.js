// No cadastro do programa, sem o cartão do nome do projeto.
import { patchTemplate, programSummary } from './lib/patch-template';

patchTemplate('mc-summary-project', [[
    '<mc-card v-if="opportunity && canSee(\'agentsSummary\')"',
    '<mc-card v-if="!mdcSummary && opportunity && canSee(\'agentsSummary\')"',
]], programSummary);
