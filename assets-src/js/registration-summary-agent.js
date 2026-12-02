// No resumo do proponente do cadastro do programa, a localização só aparece com posição no mapa.
import { patchTemplate, programSummary } from './lib/patch-template';

patchTemplate('mc-summary-agent-info', [[
    'v-if="owner.location.latitude && owner.location.longitude"',
    'v-if="owner.location.latitude && owner.location.longitude && !(mdcSummary && Number(owner.location.latitude) === 0 && Number(owner.location.longitude) === 0)"',
]], programSummary);
