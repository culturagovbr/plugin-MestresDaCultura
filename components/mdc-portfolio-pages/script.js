// Pixels de CSS por milímetro.
const PX_PER_MM = 96 / 25.4;
// Altura útil da folha A4, com folga para a impressão.
const SHEET_HEIGHT = 296 * PX_PER_MM;
// Largura da folha A4; na tela estreita as folhas viram coluna e não são medidas.
const SHEET_WIDTH = 209 * PX_PER_MM;
// Partes que se abrem para descer aos poucos: blocos, listas e itens com linhas.
const CONTAINERS = [
    '.mdc-portfolio__story', '.mdc-portfolio__acting', '.mdc-portfolio__network',
    '.mdc-portfolio__facts', '.mdc-portfolio__tags',
    '.mdc-portfolio__path', '.mdc-portfolio__path > li', '.mdc-portfolio__photos', '.mdc-portfolio__columns',
    '.mdc-portfolio__columns > div', '.mdc-portfolio__list',
].join(', ');
// Blocos que descem inteiros para a folha seguinte, a não ser que passem de meia folha.
const KEEP = '.mdc-portfolio__facts, .mdc-portfolio__acting, .mdc-portfolio__network, .mdc-portfolio__tags';
// Títulos que seguem junto do que vem depois deles.
const HEADINGS = 'h2, h3, .mdc-portfolio__segment';
// O que não é conteúdo da folha.
const FIXED = '.mdc-portfolio__art, .mdc-portfolio__footer';
// O que fica na folha em que está: o QR code do perfil no pé da folha "Quem é".
const STAYS = '.mdc-portfolio__profile';
// Parágrafos que podem ser divididos entre duas folhas.
const SPLITTABLE = '.mdc-portfolio__story > p';
// O que a arte da folha não pode cobrir.
const TEXT = 'h2, h3, p, li, figure';
// Artes da faixa azul da biografia; as demais saem se encostam nela.
const BAND_ARTS = '.mdc-portfolio__art--swirl, .mdc-portfolio__art--star-light, .mdc-portfolio__art--star-sky';
// Medidos pela caixa inteira; os demais, pelas linhas de texto.
const BOXES = 'figure';

function contentHeight(sheet) {
    sheet.style.minHeight = '0';
    const height = sheet.getBoundingClientRect().height;
    sheet.style.minHeight = '';

    return height;
}

function fits(sheet) {
    return contentHeight(sheet) <= SHEET_HEIGHT;
}

function parts(parent) {
    return [...parent.children].filter((child) => !child.matches(FIXED) && !child.matches(STAYS));
}

// Blocos inteiros que passam de meia folha quando a folha começa a ser dividida.
const OPEN = new WeakSet();

function isContainer(part) {
    return part.matches(CONTAINERS) && part.children.length > 0 && (!part.matches(KEEP) || OPEN.has(part));
}

// Onde termina o conteúdo do pedaço, sem a sobra de uma coluna esticada.
function bottom(part) {
    return isContainer(part) ? Math.max(...parts(part).map(bottom)) : part.getBoundingClientRect().bottom;
}

// O pedaço mais abaixo na folha, no fundo dos contêineres; nas colunas, o da mais comprida.
function lastPart(parent) {
    const part = parts(parent).reduce((lowest, candidate) => (bottom(candidate) >= bottom(lowest) ? candidate : lowest));

    return part && isContainer(part) ? lastPart(part) : part;
}

// A folha seguinte, sem as artes e com a régua no pé.
function nextSheet(sheet) {
    const next = document.createElement('section');
    next.className = 'mdc-portfolio__sheet mdc-portfolio__sheet--continued';
    next.append(sheet.querySelector(':scope > .mdc-portfolio__footer').cloneNode(true));
    sheet.after(next);

    return next;
}

// Posição de cada elemento na folha montada pelo servidor.
const ORDER = new WeakMap();
let numbered = 0;

function number(sheet) {
    sheet.querySelectorAll('*').forEach((element) => {
        if (!ORDER.has(element)) {
            ORDER.set(element, numbered++);
        }
    });
}

// Põe o elemento no lugar dele entre os que já estão no contêiner.
function place(target, element) {
    const after = parts(target).find((child) => ORDER.get(child) > ORDER.get(element));
    target.insertBefore(element, after ?? target.querySelector(':scope > .mdc-portfolio__footer'));
}

// Leva o pedaço para a folha seguinte, nos mesmos contêineres e na mesma ordem em que estava.
function move(part, sheet, next, copies) {
    const chain = [];

    for (let parent = part.parentElement; parent !== sheet; parent = parent.parentElement) {
        chain.unshift(parent);
    }

    let target = next;

    for (const container of chain) {
        if (!copies.has(container)) {
            const copy = container.cloneNode(false);
            copy.classList.add('mdc-portfolio__continued');
            ORDER.set(copy, ORDER.get(container));
            place(target, copy);
            copies.set(container, copy);
        }

        target = copies.get(container);
    }

    let empty = part.parentElement;
    place(target, part);

    while (empty !== sheet && !empty.children.length) {
        const parent = empty.parentElement;
        copies.get(empty)?.classList.remove('mdc-portfolio__continued');
        empty.remove();
        empty = parent;
    }
}

function leaves(parent) {
    return parts(parent).reduce((total, part) => total + (isContainer(part) ? leaves(part) : 1), 0);
}

// Divide um parágrafo só de texto entre as palavras, deixando na folha o que couber.
function splitText(part, sheet, next, copies) {
    if (!part.matches(SPLITTABLE) || part.children.length) {
        return false;
    }

    const words = part.textContent.split(/(\s+)/);
    const full = part.textContent;
    let [low, high] = [0, words.length];

    while (low < high) {
        const middle = Math.ceil((low + high) / 2);
        part.textContent = words.slice(0, middle).join('');

        if (fits(sheet)) {
            low = middle;
        } else {
            high = middle - 1;
        }
    }

    part.textContent = full;

    if (!words.slice(0, low).join('').trim()) {
        return false;
    }

    const rest = part.cloneNode(false);
    rest.textContent = words.slice(low).join('').trimStart();
    part.textContent = words.slice(0, low).join('').trimEnd();
    ORDER.set(rest, ORDER.get(part) + 0.5);
    part.after(rest);
    move(rest, sheet, next, copies);

    return true;
}

// O título que ficou no fim do contêiner, sem o conteúdo que desceu para a folha seguinte.
function orphanHeading(sheet, copies) {
    return [...sheet.querySelectorAll(HEADINGS)].find((heading) => {
        const parent = heading.parentElement;
        const after = [...parent.children].slice([...parent.children].indexOf(heading) + 1);

        return (parent === sheet || copies.has(parent)) && after.every((child) => child.matches(FIXED) || child.matches(STAYS));
    });
}

// Passa para uma folha nova o que não cabe na folha.
function paginate(sheet) {
    let next = null;
    const copies = new Map();
    sheet.querySelectorAll(KEEP).forEach((block) => block.getBoundingClientRect().height > SHEET_HEIGHT / 2 && OPEN.add(block));

    while (!fits(sheet) && parts(sheet).length) {
        const part = lastPart(sheet);
        next ??= nextSheet(sheet);

        // O último pedaço da folha só desce dividido; inteiro, fica.
        if (!splitText(part, sheet, next, copies)) {
            if (leaves(sheet) <= 1) {
                break;
            }

            move(part, sheet, next, copies);
        }

        let heading;

        while ((heading = orphanHeading(sheet, copies)) && leaves(sheet) > 1) {
            move(heading, sheet, next, copies);
        }
    }

    if (next && !parts(next).length) {
        next.remove();
    }
}

function overlaps(a, b) {
    return a.left < b.right && b.left < a.right && a.top < b.bottom && b.top < a.bottom;
}

// Tira da folha a arte que cobre algum texto ou a faixa azul da biografia.
function clearArts(sheet) {
    const range = document.createRange();
    const texts = [...sheet.querySelectorAll(TEXT)].filter((text) => !text.closest(FIXED)).flatMap((text) => {
        if (text.matches(BOXES)) {
            return [text.getBoundingClientRect()];
        }

        range.selectNodeContents(text);

        return [...range.getClientRects()];
    });

    const band = sheet.querySelector(':scope > .mdc-portfolio__story')?.getBoundingClientRect();

    sheet.querySelectorAll(':scope > .mdc-portfolio__art').forEach((art) => {
        const box = art.getBoundingClientRect();
        art.hidden = texts.some((text) => overlaps(box, text)) || (!art.matches(BAND_ARTS) && !!band && overlaps(box, band));
    });
}

// Ajusta cada folha depois da capa à folha A4.
function paginateAll(sheets) {
    sheets.querySelectorAll('.mdc-portfolio__sheet').forEach(number);
    let sheet = sheets.querySelector('.mdc-portfolio__sheet')?.nextElementSibling;

    while (sheet) {
        paginate(sheet);
        clearArts(sheet);
        sheet = sheet.nextElementSibling;
    }
}

// Na tela estreita, as folhas tomam a largura A4 só durante a impressão.
const PRINT_CLASS = 'mdc-portfolio__sheets--a4';

app.component('mdc-portfolio-pages', {
    template: $TEMPLATES['mdc-portfolio-pages'],

    props: {
        profileUrl: {
            type: String,
            required: true,
        },
    },

    mounted() {
        window.addEventListener('beforeprint', this.printLayout);
        window.addEventListener('afterprint', this.screenLayout);
    },

    beforeUnmount() {
        window.removeEventListener('beforeprint', this.printLayout);
        window.removeEventListener('afterprint', this.screenLayout);
    },

    methods: {
        // Põe o QR code do perfil nas folhas e, com as fontes prontas, pagina as folhas na largura A4.
        async arrange(qrcode) {
            const sheets = document.querySelector('.mdc-portfolio__sheets');
            sheets.querySelectorAll('.mdc-portfolio__qrcode').forEach((slot) => slot.replaceChildren(qrcode.cloneNode(true)));
            await document.fonts.ready;

            this.sheets = sheets;
            this.screen = sheets.innerHTML;
            this.paginated = (sheets.querySelector('.mdc-portfolio__sheet')?.getBoundingClientRect().width ?? 0) >= SHEET_WIDTH;

            if (this.paginated) {
                paginateAll(sheets);
            }
        },

        // Na tela estreita, monta as folhas em A4 para a impressão.
        printLayout() {
            if (!this.sheets || this.paginated) {
                return;
            }

            this.sheets.classList.add(PRINT_CLASS);
            paginateAll(this.sheets);
            this.printing = true;
        },

        // Depois da impressão, volta as folhas da tela estreita.
        screenLayout() {
            if (!this.printing) {
                return;
            }

            this.sheets.classList.remove(PRINT_CLASS);
            this.sheets.innerHTML = this.screen;
            this.printing = false;
        },
    },
});
