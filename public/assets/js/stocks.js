/* =====================================================
   stocks.js — the portfolio

   The totals, the holdings table, trades, and the charts. Money put in and
   taken out lives in stocks-capital.js, the screenshots in
   stocks-screenshots.js and the AI read of one ticker in stocks-analysis.js;
   all four share the state declared here.
===================================================== */

let stockTxns       = [];
let stockHoldings   = [];
let stockWatchlists = [];
let stockTotals     = {};
let stockCapitalFlows = [];
let stockScreenshots = [];
let editingStockId  = null;
let editingCapitalId = null;
let stkValueChart   = null;
let stkPlChart      = null;
let stkChartSeries  = [];
let stkAutoRefreshed = false;

const THAI_MONTHS_SHORT_STK = ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.',
                               'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'];
const STK_MINUS = '−';
const STK_DASH = '<span class="dim">—</span>';

document.addEventListener('DOMContentLoaded', async function () {
    if (IS_READ_ONLY) {
        // A shared page shows the totals, the cash and the latest screenshot.
        await Promise.all([loadStockPortfolio(), loadScreenshots()]);
        return;
    }

    wireTabs(document.getElementById('stkMainTabs'), () => renderUnifiedStocks());
    wireTabs(document.getElementById('stkSubTabs'), showStockPanel);
    initDropzone();
    onThemeChange(() => drawStockCharts());

    await Promise.all([
        loadStockPortfolio(),
        loadStockWatchlists(),
        loadStockTransactions(),
        loadStockChart(document.getElementById('stkChartYear')?.value),
        loadCapitalFlows(),
        loadScreenshots(),
    ]);
    // Fetch prices again when the oldest is over 15 minutes old, or one is missing.
    maybeAutoRefresh();
});

/* ── Tabs ── */

/**
 * Makes a row of [role=tab] buttons behave as one: click or arrow keys select,
 * only the selected one is in the tab order. `onSelect(button)` runs after.
 */
function wireTabs(list, onSelect) {
    if (!list) return;
    const tabs = Array.from(list.querySelectorAll('[role="tab"]'));
    const select = (tab, focus) => {
        tabs.forEach(t => {
            t.setAttribute('aria-selected', String(t === tab));
            t.tabIndex = t === tab ? 0 : -1;
        });
        if (focus) tab.focus();
        onSelect(tab);
    };
    tabs.forEach((tab, i) => {
        tab.tabIndex = tab.getAttribute('aria-selected') === 'true' ? 0 : -1;
        tab.addEventListener('click', () => select(tab, false));
        tab.addEventListener('keydown', e => {
            const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
            if (!step) return;
            e.preventDefault();
            select(tabs[(i + step + tabs.length) % tabs.length], true);
        });
    });
}

function showStockPanel(tab) {
    const name = tab.dataset.stkTab;
    document.querySelectorAll('[data-stk-panel]').forEach(p => { p.hidden = p.dataset.stkPanel !== name; });
    if (name === 'chart') {
        if (stkValueChart) stkValueChart.resize();
        if (stkPlChart) stkPlChart.resize();
    }
    if (name === 'news') loadStockNews();
    if (name === 'filings') loadStockFilings();
    if (name === 'economy') loadStockEconomy();
}

/** Opens a sub-tab from code, as the AI button on a row does. */
function openStockTab(name) {
    document.querySelector('[data-stk-tab="' + name + '"]')?.click();
}

/* ── Numbers ── */

/** A plain amount with a true minus sign, in the currency's own form. */
function plainMoney(value, prefix = '', suffix = '') {
    const n = Number(value) || 0;
    return (n < 0 ? STK_MINUS : '') + prefix + formatMoney(Math.abs(n)) + suffix;
}

/** +1,234.00 or −1,234.00, so a loss reads as one without its colour. */
function signedMoney(value) {
    const n = Number(value) || 0;
    return (n > 0 ? '+' : n < 0 ? STK_MINUS : '') + formatMoney(Math.abs(n));
}

function signedPct(value) {
    const n = Number(value) || 0;
    return (n > 0 ? '+' : n < 0 ? STK_MINUS : '') + Math.abs(n).toFixed(2) + '%';
}

/** Colours a figure as a gain or a loss; zero and unknown stay ink. */
function markSigned(el, value) {
    if (!el) return;
    const n = value == null ? 0 : Number(value);
    el.classList.toggle('gain', n > 0);
    el.classList.toggle('loss', n < 0);
}

function fmtShares(n) {
    if (n == null) return '—';
    const f = parseFloat(n);
    if (Number.isInteger(f)) return f.toString();
    return f.toFixed(4).replace(/0+$/, '').replace(/\.$/, '');
}

/* ── Portfolio summary ── */
async function loadStockPortfolio() {
    try {
        const data = await apiFetch(BASE_URL + '/api/stocks/summary');
        stockHoldings = data.holdings || [];
        stockTotals   = data.totals   || {};
        renderStockSummary();
        renderUnifiedStocks();
    } catch (err) {
        toast(err.message || 'โหลดพอร์ตไม่สำเร็จ', 'danger');
        const body = document.getElementById('stkUnifiedList');
        if (body) {
            body.innerHTML = '<tr><td colspan="13"><div class="stk-empty">โหลดพอร์ตไม่สำเร็จ '
                + '<button type="button" class="btn btn-sm" data-act="loadStockPortfolio">ลองอีกครั้ง</button></div></td></tr>';
        }
    }
}

function setText(id, text) {
    const el = document.getElementById(id);
    if (el) el.textContent = text;
    return el;
}

function renderStockSummary() {
    const t = stockTotals;

    setText('stkMarketValue', formatMoney(t.market_value || 0));
    setText('stkCostBasis', formatMoney(t.cost_basis || 0));

    const unrealized = t.unrealized_pl || 0;
    markSigned(setText('stkUnrealized', signedMoney(unrealized)), unrealized);

    const note = document.getElementById('stkUnrealizedPct');
    if (note) {
        const cost = t.cost_basis || 0;
        note.textContent = cost > 0 ? signedPct(unrealized / cost * 100) + ' ของต้นทุน' : '';
        markSigned(note, cost > 0 ? unrealized : 0);
    }

    const realized = t.realized_pl || 0;
    markSigned(setText('stkRealized', signedMoney(realized)), realized);

    // Money put in and taken out, by currency
    const cap = t.capital || {};
    const thb = cap.THB || { net_capital: 0, cash_balance: 0 };
    const usd = cap.USD || { net_capital: 0, cash_balance: 0 };

    setText('capNetTHB', plainMoney(thb.net_capital, '', ' บาท'));
    markSigned(setText('capCashTHB', plainMoney(thb.cash_balance, '', ' บาท')), thb.cash_balance);
    setText('capNetUSD', plainMoney(usd.net_capital, '$'));
    markSigned(setText('capCashUSD', plainMoney(usd.cash_balance, '$')), usd.cash_balance);
    setText('sideNetTHB', plainMoney(thb.net_capital, '', ' บาท'));
    markSigned(setText('sideCashTHB', plainMoney(thb.cash_balance, '', ' บาท')), thb.cash_balance);

    const latest = stockHoldings.map(h => h.fetched_at).filter(Boolean).sort().pop();
    setText('stkRefreshedAt', latest ? 'ราคาล่าสุด ' + formatDateTime(latest) : '');
}

/* ── Watchlist ── */
async function loadStockWatchlists() {
    try {
        const data = await apiFetch(BASE_URL + '/api/stocks/watchlists');
        stockWatchlists = data.watchlists || [];
        renderUnifiedStocks();
    } catch (err) {
        console.error(err);
    }
}

async function toggleWatchlist(ticker, market) {
    const isWl = stockWatchlists.some(w => w.ticker === ticker);
    const action = isWl ? 'remove' : 'add';

    // Show the change at once; it is put right again if the save fails.
    if (action === 'add') {
        stockWatchlists.push({ ticker, market, isTemp: true });
    } else {
        stockWatchlists = stockWatchlists.filter(w => w.ticker !== ticker);
    }
    renderUnifiedStocks();

    try {
        await apiFetch(BASE_URL + '/api/stocks/watchlists/toggle', {
            method: 'POST',
            body: JSON.stringify({ ticker, market, action })
        });
        loadStockWatchlists();
    } catch (err) {
        toast('บันทึกรายการที่ติดตามไม่สำเร็จ', 'danger');
        loadStockWatchlists();
    }
}

function analyzeStockInstantly(ticker, market) {
    const tInput = document.getElementById('stkAnalyzeTicker');
    const mSelect = document.getElementById('stkAnalyzeMarket');
    if (tInput) tInput.value = ticker;
    if (mSelect) mSelect.value = market;

    openStockTab('analysis');
    document.querySelector('[data-stk-panel="analysis"]')?.scrollIntoView({ block: 'start' });
    runStockAnalysis();
}

/* ── The holdings table ── */
function formatMetric(val) {
    if (val == null || val === '') return STK_DASH;
    const num = parseFloat(val);
    return isNaN(num) ? STK_DASH : num.toFixed(2);
}

/** What the table lists for a tab, each with the holding and watchlist rows merged. */
function stockRowsFor(tab) {
    const merged = (ticker, fallbackMarket) => {
        const holding = stockHoldings.find(h => h.ticker === ticker);
        const wl = stockWatchlists.find(w => w.ticker === ticker);
        return {
            ticker,
            market: holding ? holding.market : (wl ? wl.market : (fallbackMarket || 'US')),
            holding,
            wl,
            isWl: !!wl,
        };
    };

    if (tab === 'portfolio') {
        return stockHoldings.map(h => merged(h.ticker, h.market))
            .sort((a, b) => (b.holding?.market_value || 0) - (a.holding?.market_value || 0));
    }
    if (tab === 'watchlists') {
        return stockWatchlists.map(w => merged(w.ticker, w.market)).sort((a, b) => a.ticker.localeCompare(b.ticker));
    }
    const tickers = new Set([...stockHoldings.map(h => h.ticker), ...stockWatchlists.map(w => w.ticker)]);
    const rows = Array.from(tickers).map(t => merged(t));
    return (tab === 'all' ? rows : rows.filter(r => r.market === tab)).sort((a, b) => a.ticker.localeCompare(b.ticker));
}

const EMPTY_TABLE = {
    portfolio:  ['ยังไม่มีหุ้นในพอร์ต', 'บันทึกรายการซื้อ แล้วหุ้นจะมาอยู่ตรงนี้พร้อมกำไรขาดทุน'],
    watchlists: ['ยังไม่ได้ติดตามหุ้นตัวไหน', 'กดดาวหน้าชื่อหุ้นในแท็บ "ทั้งหมด" เพื่อดูราคาและตัวชี้วัดโดยไม่ต้องซื้อ'],
};

function stockRow(item, isPortfolio) {
    const h = item.holding || {};
    const wl = item.wl || {};
    const tickerAttr = escHtml(item.ticker);
    const args = escHtml(JSON.stringify([item.ticker, item.market]));

    const lastPrice = h.last_price ?? wl.last_price;
    const dayChange = h.day_change ?? wl.day_change;
    const dayChangePct = h.day_change_pct ?? wl.day_change_pct;
    const currency = h.currency || (item.market === 'SET' ? 'THB' : 'USD');

    const metric = key => formatMetric(h[key] ?? wl[key]);
    const hasHolding = h.shares != null && Number(h.shares) !== 0;

    const dayCell = dayChange == null
        ? '<td class="num">' + STK_DASH + '</td>'
        : '<td class="num ' + (dayChange > 0 ? 'gain' : dayChange < 0 ? 'loss' : '') + '">' + signedMoney(dayChange)
            + (dayChangePct != null ? '<small>' + signedPct(dayChangePct) + '</small>' : '') + '</td>';

    let cells = '<td class="stk-sticky"><button type="button" class="star" data-act="toggleWatchlist" data-args="' + args + '"'
        + ' aria-pressed="' + item.isWl + '" aria-label="' + (item.isWl ? 'เลิกติดตาม ' : 'ติดตาม ') + tickerAttr + '">'
        + '<svg class="icon" aria-hidden="true"><use href="#i-star"/></svg></button>'
        + '<span class="stk-ticker">' + tickerAttr + '</span><span class="tag">' + escHtml(item.market) + '</span></td>'
        + '<td class="num">' + (lastPrice == null ? STK_DASH : formatMoney(lastPrice)) + '</td>'
        + dayCell
        + '<td class="num">' + metric('pe_ratio') + '</td>'
        + '<td class="num">' + metric('forward_pe') + '</td>'
        + '<td class="num">' + metric('peg_ratio') + '</td>'
        + '<td class="num">' + metric('p_fcf_ratio') + '</td>'
        + '<td class="num">' + metric('eps') + '</td>';

    if (isPortfolio) {
        const pl = h.unrealized_pl;
        const plPct = h.unrealized_pct;
        cells += '<td class="num">' + (hasHolding ? fmtShares(h.shares) : STK_DASH) + '</td>'
            + '<td class="num">' + (h.avg_cost == null ? STK_DASH : formatMoney(h.avg_cost) + '<small>' + escHtml(currency) + '</small>') + '</td>'
            + '<td class="num">' + (h.market_value == null ? STK_DASH : formatMoney(h.market_value)) + '</td>'
            + (pl == null
                ? '<td class="num">' + STK_DASH + '</td>'
                : '<td class="num ' + (pl > 0 ? 'gain' : pl < 0 ? 'loss' : '') + '">' + signedMoney(pl)
                    + (plPct != null ? '<small>' + signedPct(plPct) + '</small>' : '') + '</td>');
    }

    cells += '<td class="stk-act"><button type="button" class="btn btn-sm" data-act="analyzeStockInstantly" data-args="' + args + '"'
        + ' aria-label="วิเคราะห์ ' + tickerAttr + ' ด้วย AI">วิเคราะห์</button></td>';
    return '<tr>' + cells + '</tr>';
}

function renderUnifiedStocks() {
    const tbody = document.getElementById('stkUnifiedList');
    if (!tbody) return;

    const tab = document.querySelector('#stkMainTabs [aria-selected="true"]')?.dataset.mainTab || 'portfolio';
    const isPortfolio = tab === 'portfolio';
    document.getElementById('stkTable').dataset.view = isPortfolio ? 'portfolio' : 'list';

    const rows = stockRowsFor(tab);
    if (!rows.length) {
        const [title, text] = EMPTY_TABLE[tab] || ['ไม่มีหุ้นในหมวดนี้', 'ยังไม่มีหุ้นที่บันทึกหรือติดตามไว้ในตลาดนี้'];
        const action = tab === 'portfolio' ? ' <button type="button" class="btn btn-sm btn-primary" data-act="openAddStock">บันทึกรายการแรก</button>' : '';
        tbody.innerHTML = '<tr><td colspan="' + (isPortfolio ? 13 : 9) + '"><div class="stk-empty"><strong>' + title + '</strong>' + text + action + '</div></td></tr>';
        return;
    }
    tbody.innerHTML = rows.map(item => stockRow(item, isPortfolio)).join('');
}

/* ── What a ratio means ── */
const METRICS = {
    pe: {
        title: 'P/E (ราคาต่อกำไร)',
        meaning: 'ราคาหุ้นเทียบกับกำไรสุทธิต่อหุ้น (EPS) ของ 12 เดือนที่ผ่านมา',
        formula: 'ราคาหุ้นปัจจุบัน ÷ กำไรต่อหุ้น (EPS)',
        heading: 'อ่านค่าอย่างไร',
        points: [
            'ค่าต่ำมักหมายถึงราคาถูก หรือบริษัทโตช้า',
            'ค่าสูงหมายถึงนักลงทุนยอมจ่ายแพงเพราะคาดว่ากำไรจะโตต่อ',
            'เทียบกับบริษัทในอุตสาหกรรมเดียวกันจึงจะมีความหมาย',
        ],
    },
    forward_pe: {
        title: 'Forward P/E',
        meaning: 'ราคาหุ้นเทียบกับกำไรต่อหุ้นที่นักวิเคราะห์คาดไว้ในอีก 12 เดือนข้างหน้า',
        formula: 'ราคาหุ้นปัจจุบัน ÷ กำไรต่อหุ้นที่คาดการณ์',
        heading: 'อ่านค่าอย่างไร',
        points: [
            'ถ้าต่ำกว่า P/E ปัจจุบัน แปลว่านักวิเคราะห์คาดว่ากำไรจะเพิ่ม',
            'แม่นเท่าที่ประมาณการกำไรแม่น ประมาณการพลาดได้',
        ],
    },
    peg: {
        title: 'PEG (P/E เทียบกับการเติบโต)',
        meaning: 'ปรับ P/E ด้วยอัตราการเติบโตของกำไร เพื่อดูว่าราคาคุ้มกับการเติบโตหรือไม่',
        formula: 'P/E ÷ อัตราการเติบโตของกำไร (% ต่อปี)',
        heading: 'เกณฑ์คร่าวๆ',
        points: [
            'ต่ำกว่า 1 ราคาต่ำกว่าอัตราการเติบโต',
            'ราว 1 ราคาพอเหมาะกับการเติบโต',
            'สูงกว่า 1 ราคาแพงเมื่อเทียบกับการเติบโต',
        ],
    },
    p_fcf: {
        title: 'P/FCF (ราคาต่อกระแสเงินสดอิสระ)',
        meaning: 'ราคาหุ้นเทียบกับเงินสดที่บริษัทเหลือจริงหลังหักเงินลงทุนในสินทรัพย์',
        formula: 'ราคาหุ้นปัจจุบัน ÷ กระแสเงินสดอิสระต่อหุ้น',
        heading: 'ทำไมดู',
        points: [
            'ปรุงแต่งยากกว่ากำไรทางบัญชี เพราะเป็นเงินสดที่จ่ายปันผล ซื้อหุ้นคืน หรือลดหนี้ได้จริง',
            'ค่าต่ำ แปลว่าสร้างเงินสดได้ดีเมื่อเทียบกับราคา',
        ],
    },
    eps: {
        title: 'EPS (กำไรต่อหุ้น)',
        meaning: 'ส่วนแบ่งกำไรสุทธิของบริษัทที่ตกแก่หุ้นสามัญหนึ่งหุ้น',
        formula: '(กำไรสุทธิ − ปันผลหุ้นบุริมสิทธิ) ÷ จำนวนหุ้นสามัญ',
        heading: 'ดูอย่างไร',
        points: [
            'เป็นตัวตั้งของ P/E และการประเมินมูลค่าส่วนใหญ่',
            'ควรโตต่อเนื่องหลายปี และโตจากกำไรจริง ไม่ใช่จากการซื้อหุ้นคืนจนจำนวนหุ้นลด',
        ],
    },
};

function showMetricExplain(metric) {
    const m = METRICS[metric];
    if (!m) return;
    document.getElementById('metricTitle').textContent = m.title;
    document.getElementById('metricBody').innerHTML =
        '<p><strong>ความหมาย</strong> ' + escHtml(m.meaning) + '</p>'
        + '<p><strong>สูตร</strong> ' + escHtml(m.formula) + '</p>'
        + '<h3 class="subhead">' + escHtml(m.heading) + '</h3>'
        + '<ul>' + m.points.map(p => '<li>' + escHtml(p) + '</li>').join('') + '</ul>';
    openModal('metricModal');
}

/* ── Trades ── */
async function loadStockTransactions() {
    const params = new URLSearchParams();
    const ticker = document.getElementById('stkTickerFilter')?.value.trim();
    const market = document.getElementById('stkMarketFilter')?.value || '';
    if (ticker) params.set('ticker', ticker.toUpperCase());
    if (market) params.set('market', market);
    try {
        const data = await apiFetch(BASE_URL + '/api/stocks?' + params.toString());
        stockTxns = data.transactions || [];
        renderStockTxnList();
    } catch (err) {
        toast(err.message || 'โหลดรายการไม่สำเร็จ', 'danger');
    }
}

/** หัวตารางของแต่ละฝั่ง "ชื่อ|num" = คอลัมน์ตัวเลขชิดขวา */
const TXN_COLUMNS = {
    buy:  ['วันที่', 'หุ้น', 'จำนวน|num', 'ราคา|num', 'ค่าธรรมเนียม|num', 'จ่ายรวม|num'],
    sell: ['วันที่', 'หุ้น', 'จำนวน|num', 'ราคา|num', 'ค่าธรรมเนียม|num', 'ได้รับ|num', 'กำไร/ขาดทุน|num', 'เงินที่ได้'],
};

/** ฝั่งที่กำลังดูในแท็บซื้อขาย: 'buy' หรือ 'sell' */
function txnViewSide() {
    return document.querySelector('input[name="stkTxnSide"]:checked')?.value || 'buy';
}

/** เงินที่ออกหรือเข้าพอร์ตจากรายการนี้: ซื้อ = จ่ายรวมค่าธรรมเนียม, ขาย = ได้รับหลังหักค่าธรรมเนียม */
function txnCash(t) {
    const gross = parseFloat(t.quantity) * parseFloat(t.price);
    const fee = parseFloat(t.fee) || 0;
    return t.side === 'buy' ? gross + fee : gross - fee;
}

/**
 * วาดตารางของฝั่งที่เลือก (ซื้อหรือขาย) และบรรทัดยอดรวมเหนือตาราง
 * กำไรต่อครั้ง (realized_pl) มาจากเซิร์ฟเวอร์ ซึ่งใช้สูตรเดียวกับหน้าสรุปพอร์ต
 */
function renderStockTxnList() {
    const tbody = document.getElementById('stkTxnList');
    if (!tbody) return;
    const side = txnViewSide();
    const columns = TXN_COLUMNS[side];

    document.getElementById('stkTxnHead').innerHTML = '<tr>'
        + columns.map(c => {
            const [label, kind] = c.split('|');
            return '<th scope="col"' + (kind ? ' class="num"' : '') + '>' + label + '</th>';
        }).join('')
        + '<th scope="col"><span class="sr-only">แก้ไข</span></th></tr>';

    const rows = stockTxns.filter(t => t.side === side);
    renderTxnTotals(side, rows);

    if (!rows.length) {
        const filtered = document.getElementById('stkTickerFilter')?.value || document.getElementById('stkMarketFilter')?.value;
        const empty = side === 'buy'
            ? '<strong>ยังไม่มีรายการซื้อ</strong>กด "บันทึกรายการ" ด้านบนเพื่อเพิ่มรายการแรก'
            : '<strong>ยังไม่มีรายการขาย</strong>ขายแล้วจะเห็นกำไรของแต่ละครั้ง และเงินที่ได้ไปไหนที่นี่';
        tbody.innerHTML = '<tr><td colspan="' + (columns.length + 1) + '"><div class="stk-empty">'
            + (filtered ? 'ไม่พบรายการที่ตรงกับตัวกรอง' : empty) + '</div></td></tr>';
        return;
    }

    tbody.innerHTML = rows.map(t => {
        const cur = '<small>' + escHtml(t.currency) + '</small>';
        let cells = '<td>' + escHtml(formatDate(t.txn_date)) + '</td>'
            + '<td><span class="stk-ticker">' + escHtml(t.ticker) + '</span><span class="tag">' + escHtml(t.market) + '</span></td>'
            + '<td class="num">' + fmtShares(t.quantity) + '</td>'
            + '<td class="num">' + formatMoney(t.price) + cur + '</td>'
            + '<td class="num">' + formatMoney(t.fee) + '</td>'
            + '<td class="num">' + formatMoney(txnCash(t)) + cur + '</td>';
        if (side === 'sell') {
            const pl = Number(t.realized_pl) || 0;
            cells += '<td class="num ' + (pl > 0 ? 'gain' : pl < 0 ? 'loss' : '') + '">' + signedMoney(pl) + cur + '</td>'
                + '<td>' + proceedsLabel(t) + '</td>';
        }
        return '<tr>' + cells
            + '<td class="stk-act"><button type="button" class="icon-btn sm" data-act="openEditStock" data-args="[' + t.id + ']" aria-label="แก้ไขรายการ ' + escHtml(t.ticker) + '"><svg class="icon" aria-hidden="true"><use href="#i-edit"/></svg></button></td>'
            + '</tr>';
    }).join('');
}

/** ป้ายบอกว่าเงินจากการขายครั้งนี้ไปไหน รายการขายเก่าที่ไม่ได้เลือกไว้แสดงว่า "ไม่ได้ระบุ" ไม่เดาให้ */
function proceedsLabel(t) {
    if (t.proceeds_action === 'reinvest') return '<span class="stk-proceeds-tag">ลงทุนต่อ</span>';
    if (t.proceeds_action === 'withdraw') {
        return '<span class="stk-proceeds-tag is-out">ถอน ' + formatMoney(t.withdraw_amount) + ' ' + escHtml(t.withdraw_currency || '') + '</span>';
    }
    return '<span class="dim">ไม่ได้ระบุ</span>';
}

/**
 * บรรทัดยอดรวมของฝั่งที่ดูอยู่ แยกตามสกุลเงิน ไม่แปลงสกุล
 * ซื้อ: "ซื้อรวม 1,000.00 USD" / ขาย: "ได้รับรวม 1,200.00 USD กำไร +200.00"
 */
function renderTxnTotals(side, rows) {
    const line = document.getElementById('stkTxnTotal');
    if (!line) return;
    const byCurrency = {};
    rows.forEach(t => {
        const sum = byCurrency[t.currency] || (byCurrency[t.currency] = { cash: 0, pl: 0 });
        sum.cash += txnCash(t);
        sum.pl += Number(t.realized_pl) || 0;
    });
    const parts = Object.entries(byCurrency).map(([currency, sum]) => {
        let text = '<b class="num">' + formatMoney(sum.cash) + '</b> ' + escHtml(currency);
        if (side === 'sell') {
            text += ' กำไร <b class="num ' + (sum.pl > 0 ? 'gain' : sum.pl < 0 ? 'loss' : '') + '">' + signedMoney(sum.pl) + '</b>';
        }
        return text;
    });
    line.innerHTML = parts.length ? (side === 'buy' ? 'ซื้อรวม ' : 'ได้รับรวม ') + parts.join(' · ') : '';
}

/* ── Charts ── */
async function loadStockChart(year) {
    if (typeof Chart === 'undefined') return;
    try {
        const data = await apiFetch(BASE_URL + '/api/stocks/chart?year=' + year);
        stkChartSeries = data.series || [];
        drawStockCharts();
    } catch (err) {
        toast(err.message || 'โหลดกราฟไม่สำเร็จ', 'danger');
    }
}

function stkChartOpts(theme) {
    const font = { family: theme.font, size: 12 };
    return {
        responsive: true,
        maintainAspectRatio: false,
        animation: chartAnimation(),
        plugins: {
            legend: { position: 'top', align: 'end', labels: { boxWidth: 12, boxHeight: 12, padding: 16, font, color: theme.ink } },
            tooltip: {
                padding: 10,
                cornerRadius: 6,
                backgroundColor: theme.ink,
                titleColor: theme.paper,
                bodyColor: theme.paper,
                titleFont: font,
                bodyFont: font,
                callbacks: { label: ctx => ' ' + ctx.dataset.label + ': ' + formatMoney(ctx.parsed.y) + ' บาท' },
            },
        },
        scales: {
            x: { ticks: { font, color: theme.pencil }, grid: { display: false } },
            y: { ticks: { font, color: theme.pencil, callback: v => Number(v).toLocaleString('th-TH') }, grid: { color: theme.rule } },
        },
    };
}

function drawStockCharts() {
    if (typeof Chart === 'undefined') return;
    const theme = chartTheme();

    const valueCanvas = document.getElementById('stkValueChart');
    if (valueCanvas) {
        if (stkValueChart) stkValueChart.destroy();
        const line = (label, values, color, dash) => ({
            label,
            data: values,
            borderColor: color,
            backgroundColor: withAlpha(color, 0.1),
            borderWidth: 2,
            borderDash: dash,
            tension: 0.25,
            fill: false,
            pointRadius: 3,
        });
        stkValueChart = new Chart(valueCanvas, {
            type: 'line',
            data: {
                labels: stkChartSeries.map(s => THAI_MONTHS_SHORT_STK[s.month - 1]),
                datasets: [
                    line('ต้นทุนสะสม', stkChartSeries.map(s => s.cost_basis), theme.pencil, [5, 4]),
                    line('มูลค่าตลาด (ประมาณ)', stkChartSeries.map(s => s.market_value), theme.ink, []),
                ],
            },
            options: stkChartOpts(theme),
        });
    }

    const plCanvas = document.getElementById('stkPlChart');
    if (plCanvas) {
        if (stkPlChart) stkPlChart.destroy();
        const pls = stockHoldings.map(h => h.unrealized_pl || 0);
        stkPlChart = new Chart(plCanvas, {
            type: 'bar',
            data: {
                labels: stockHoldings.map(h => h.ticker),
                datasets: [{
                    label: 'กำไร/ขาดทุนที่ยังไม่ปิด',
                    data: pls,
                    backgroundColor: pls.map(v => v >= 0 ? theme.income : theme.expense),
                    borderWidth: 0,
                    borderRadius: 0,
                    maxBarThickness: 44,
                }],
            },
            options: (() => {
                // One legend swatch cannot stand for red and green bars; the caption says what it is.
                const options = stkChartOpts(theme);
                options.plugins.legend.display = false;
                return options;
            })(),
        });
    }
}

/* ── News, SEC filings and economic data ── */

/** ลิงก์ไปแท็บคีย์หุ้นในหน้าตั้งค่า ใช้ในข้อความ "ยังไม่มีคีย์" */
function stkSettingsLink(text) {
    return '<a href="' + escHtml(BASE_URL + '/settings#stock-api') + '">' + escHtml(text) + '</a>';
}

/** ข้อความบอกว่าขาดคีย์ของแหล่งไหน พร้อมลิงก์ไปหน้าตั้งค่า */
function stkNeedKeyMessage(label) {
    return '<strong>ยังไม่ได้ตั้งค่าคีย์ ' + escHtml(label) + '</strong>'
        + 'เพิ่มคีย์ได้ที่ ' + stkSettingsLink('ตั้งค่า API หุ้น') + ' แล้วกลับมาเปิดแท็บนี้ใหม่';
}

/** แถว skeleton สำหรับตารางที่กำลังโหลด */
function stkLoadingRow(colspan, width = 'skel-w-60') {
    return '<tr><td colspan="' + colspan + '"><span class="skel ' + width + '"></span></td></tr>';
}

/** skeleton ของการ์ดเศรษฐกิจหนึ่งใบ */
function stkSkeletonFacts(count) {
    let out = '';
    for (let i = 0; i < count; i++) {
        out += '<div class="fact"><div class="k"><span class="skel skel-w-45"></span></div>'
            + '<div class="v"><span class="skel skel-w-52"></span></div></div>';
    }
    return out;
}

/** ตัวเลขพร้อมเครื่องหมายบวก/ลบ (จุดทศนิยมตามที่กำหนด) */
function stkSignedNumber(value, digits = 2) {
    const n = Number(value);
    return (n > 0 ? '+' : n < 0 ? STK_MINUS : '') + Math.abs(n).toFixed(digits);
}

/** โหลดพาดหัวข่าวล่าสุดของหุ้นในพอร์ต/รายการที่ติดตามจาก Marketaux */
async function loadStockNews() {
    const body = document.getElementById('stkNewsList');
    if (!body) return;
    body.innerHTML = stkLoadingRow(4);

    try {
        const data = await apiFetch(BASE_URL + '/api/stocks/news');
        const articles = data.articles || [];

        if (!articles.length) {
            const hint = (data.symbols || []).length
                ? 'ยังไม่มีข่าวของหุ้นเหล่านี้ในขณะนี้ ลองรีเฟรชใหม่ภายหลัง'
                : 'ยังไม่มีหุ้นในพอร์ตหรือรายการที่ติดตาม เพิ่มหุ้นก่อนแล้วข่าวจะมาแสดงที่นี่';
            body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>ยังไม่มีข่าว</strong>' + hint + '</div></td></tr>';
            return;
        }

        body.innerHTML = articles.map(a => {
            const title = a.url
                ? '<a href="' + escHtml(a.url) + '" target="_blank" rel="noopener">' + escHtml(a.title) + '</a>'
                : escHtml(a.title);
            const symbols = (a.symbols || []).map(s => '<span class="tag">' + escHtml(s) + '</span>').join(' ');
            return '<tr><td>' + title + '</td>'
                + '<td>' + escHtml(a.source || '—') + '</td>'
                + '<td>' + escHtml(formatDateTime(a.published_at) || '—') + '</td>'
                + '<td>' + (symbols || STK_DASH) + '</td></tr>';
        }).join('');
    } catch (err) {
        if (err.data && err.data.needs_key) {
            body.innerHTML = '<tr><td colspan="4"><div class="stk-empty">' + stkNeedKeyMessage('Marketaux') + '</div></td></tr>';
            return;
        }
        body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>โหลดข่าวไม่สำเร็จ</strong>'
            + escHtml(err.message || 'ลองอีกครั้งภายหลัง') + '</div></td></tr>';
    }
}

/** ใส่รายชื่อหุ้นสหรัฐใน dropdown ของแท็บ SEC */
function renderSecTickers(select, tickers, active) {
    if (!select) return;
    if (!tickers.length) {
        select.innerHTML = '<option value="">ไม่มีหุ้นสหรัฐ</option>';
        select.disabled = true;
        return;
    }
    select.disabled = false;
    select.innerHTML = tickers.map(t =>
        '<option value="' + escHtml(t) + '"' + (t === active ? ' selected' : '') + '>' + escHtml(t) + '</option>'
    ).join('');
}

/** โหลดเอกสาร 10-K/10-Q/8-K ของหุ้นสหรัฐจาก SEC (ไม่ต้องใช้คีย์) */
async function loadStockFilings(ticker) {
    const body = document.getElementById('stkFilingsList');
    const select = document.getElementById('stkSecTicker');
    if (!body) return;

    const chosen = typeof ticker === 'string' ? ticker : (select?.value || '');
    body.innerHTML = stkLoadingRow(4, 'skel-w-52');

    try {
        const params = new URLSearchParams();
        if (chosen) params.set('ticker', chosen);
        const data = await apiFetch(BASE_URL + '/api/stocks/filings?' + params.toString());
        renderSecTickers(select, data.tickers || [], data.ticker || '');

        if (data.us_only) {
            body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>SEC ใช้กับบริษัทสหรัฐเท่านั้น</strong>'
                + escHtml(data.message || '') + '</div></td></tr>';
            return;
        }
        if (!(data.tickers || []).length) {
            body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>ยังไม่มีหุ้นสหรัฐในพอร์ต</strong>'
                + escHtml(data.message || 'SEC แสดงเอกสารของบริษัทสหรัฐเท่านั้น') + '</div></td></tr>';
            return;
        }

        const filings = data.filings || [];
        if (!filings.length) {
            body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>ยังไม่มีเอกสาร</strong>ไม่พบ 10-K, 10-Q หรือ 8-K ของ '
                + escHtml(data.ticker || '') + '</div></td></tr>';
            return;
        }

        body.innerHTML = filings.map(f => {
            const link = f.url
                ? '<a href="' + escHtml(f.url) + '" target="_blank" rel="noopener">เปิดเอกสาร</a>'
                : STK_DASH;
            return '<tr><td><span class="tag">' + escHtml(f.form) + '</span></td>'
                + '<td>' + escHtml(formatDate(f.filed_at) || '—') + '</td>'
                + '<td>' + escHtml(formatDate(f.period) || '—') + '</td>'
                + '<td>' + link + '</td></tr>';
        }).join('');
    } catch (err) {
        body.innerHTML = '<tr><td colspan="4"><div class="stk-empty"><strong>โหลดเอกสาร SEC ไม่สำเร็จ</strong>'
            + escHtml(err.message || 'ลองอีกครั้งภายหลัง') + '</div></td></tr>';
    }
}

/** การ์ดเศรษฐกิจหนึ่งใบ (ใช้สไตล์ .fact เดียวกับยอดรวมด้านบน) */
function stkEconomyCard(label, value, unit, change, date) {
    const changeClass = Number(change) > 0 ? 'gain' : Number(change) < 0 ? 'loss' : '';
    return '<div class="fact"><div class="k">' + escHtml(label) + '</div>'
        + '<div class="v">' + escHtml(value) + '<small>' + escHtml(unit) + '</small></div>'
        + (change != null
            ? '<div class="note ' + changeClass + '">' + escHtml(stkSignedNumber(change)) + ' จากครั้งก่อน</div>'
            : '')
        + '<div class="note">' + escHtml(formatDate(date) || '—') + '</div>'
        + '</div>';
}

/** โหลดค่าเศรษฐกิจจาก FRED และอัตรา USD/THB จาก BOT */
async function loadStockEconomy() {
    const cards = document.getElementById('stkEconomyCards');
    const status = document.getElementById('stkEconomyStatus');
    if (!cards) return;

    cards.innerHTML = stkSkeletonFacts(5);
    if (status) { status.hidden = true; status.innerHTML = ''; }

    try {
        const data = await apiFetch(BASE_URL + '/api/stocks/economy');
        const fred = data.fred || {};
        const bot = data.bot || {};
        const parts = [];
        const notes = [];

        if (fred.needs_key) notes.push('FRED: ' + stkSettingsLink('เพิ่มคีย์ FRED'));
        else if (fred.error) notes.push('FRED: ' + escHtml(fred.error));
        (fred.cards || []).forEach(c => {
            parts.push(stkEconomyCard(c.label, Number(c.value).toFixed(2), c.unit || '', c.change, c.date));
        });

        if (bot.needs_key) notes.push('BOT: ' + stkSettingsLink('เพิ่มคีย์ BOT'));
        else if (bot.error) notes.push('BOT: ' + escHtml(bot.error));
        else if (bot.rate != null) {
            parts.push(stkEconomyCard('USD/THB (BOT)', Number(bot.rate).toFixed(4), 'บาท', null, bot.date));
            if (bot.policy_rate != null) {
                parts.push(stkEconomyCard('อัตราดอกเบี้ยนโยบาย (BOT)', Number(bot.policy_rate).toFixed(2), '%', null, bot.policy_date));
            }
        }

        cards.innerHTML = parts.length
            ? parts.join('')
            : '<div class="fact"><div class="k">ข้อมูลเศรษฐกิจ</div><div class="v">—</div></div>';
        if (status && notes.length) {
            status.hidden = false;
            status.innerHTML = notes.join(' · ');
        }
    } catch (err) {
        if (err.data && err.data.needs_key) {
            const keys = Array.isArray(err.data.needs_key) ? err.data.needs_key : [err.data.needs_key];
            const links = keys.map(k => {
                const label = String(k).toUpperCase();
                return stkSettingsLink('เพิ่มคีย์ ' + label);
            }).join(' · ');
            cards.innerHTML = '<div class="fact"><div class="k">ข้อมูลเศรษฐกิจ</div><div class="v">—</div>'
                + '<div class="note">ยังไม่ได้ตั้งค่าคีย์ FRED/BOT · ' + links + '</div></div>';
            return;
        }
        cards.innerHTML = '<div class="fact"><div class="k">ข้อมูลเศรษฐกิจ</div><div class="v">—</div>'
            + '<div class="note">' + escHtml(err.message || 'โหลดไม่สำเร็จ ลองอีกครั้งภายหลัง') + '</div></div>';
    }
}

/* ── Refresh prices ── */
async function refreshPrices(silent = false) {
    const btn = document.getElementById('stkRefreshBtn');
    const label = btn?.querySelector('span');
    if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
    if (label) label.textContent = 'กำลังดึงราคา…';
    try {
        const res = await apiFetch(BASE_URL + '/api/stocks/refresh', {
            method: 'POST',
            body: JSON.stringify({ auto: silent === true })
        });
        await loadStockPortfolio();
        const year = document.getElementById('stkChartYear')?.value;
        if (year) await loadStockChart(year);

        if (silent !== true) {
            const errs = Object.keys(res.errors || {});
            const ok = (res.updated || []).length;
            const sk = (res.skipped || []).length;
            let msg = 'อัปเดต ' + ok + ' · ข้าม ' + sk + ' (อัปเดตใหม่ได้ในอีก 5 นาที)';
            if (errs.length) msg += ' · พลาด ' + errs.length;
            toast(msg, errs.length ? 'warning' : 'success');
        }
    } catch (err) {
        if (silent !== true) toast(err.message || 'รีเฟรชไม่สำเร็จ', 'danger');
    } finally {
        if (btn) { btn.disabled = false; btn.removeAttribute('aria-busy'); }
        if (label) label.textContent = 'รีเฟรชราคา';
    }
}

function maybeAutoRefresh() {
    if (stkAutoRefreshed) return;
    stkAutoRefreshed = true;
    if (!stockHoldings.length) return;
    const now = Date.now();
    const STALE_MS = 15 * 60 * 1000;
    const stale = stockHoldings.some(h => {
        if (!h.fetched_at) return true;
        const t = Date.parse(h.fetched_at.replace(' ', 'T'));
        return isNaN(t) || (now - t) > STALE_MS;
    });
    if (stale) refreshPrices(true);
}

/* ── The trade form ── */
function stkError(message) {
    const line = document.getElementById('stkError');
    line.textContent = message;
    line.hidden = message === '';
}

function stockSide() {
    return document.querySelector('input[name="stkSide"]:checked')?.value || 'buy';
}

function setStockSide(side) {
    const radio = document.querySelector('input[name="stkSide"][value="' + side + '"]');
    if (radio) radio.checked = true;
}

/** ตัวเลือกเงินจากการขายที่ติ๊กอยู่ หรือ null (รายการขายเก่าที่ยังไม่เคยเลือก) */
function proceedsChoice() {
    return document.querySelector('input[name="stkProceeds"]:checked')?.value || null;
}

/** ติ๊กตัวเลือกเงินจากการขาย null = ไม่ติ๊กอะไร */
function setProceedsChoice(value) {
    document.querySelectorAll('input[name="stkProceeds"]').forEach(r => { r.checked = r.value === value; });
}

/** ยอดถอนที่คำนวณให้: เงินที่ได้จากการขายหลังหักค่าธรรมเนียม (จำนวน × ราคา − ค่าธรรมเนียม) */
function defaultWithdrawAmount() {
    const qty = parseFloat(document.getElementById('stkQty').value) || 0;
    const price = parseFloat(document.getElementById('stkPrice').value) || 0;
    const fee = parseFloat(document.getElementById('stkFee').value) || 0;
    return Math.max(0, qty * price - fee);
}

/** สกุลที่ถอนที่คำนวณให้: สกุลของรายการถ้าเป็น THB/USD ไม่งั้น THB (แท็บเงินลงทุนรับแค่สองสกุลนี้) */
function defaultWithdrawCurrency() {
    const saleCurrency = document.getElementById('stkCurrency').value.trim().toUpperCase();
    return ['THB', 'USD'].includes(saleCurrency) ? saleCurrency : 'THB';
}

/**
 * เตรียมช่องยอดถอนตอนเปิดฟอร์ม (เรียกหลังเติมจำนวน ราคา ค่าธรรมเนียม และสกุลของรายการแล้ว)
 * ยอดและสกุลเดิมที่ตรงกับค่าที่คำนวณได้ นับว่ายังเป็นค่าคำนวณ แก้จำนวนหุ้นแล้วจะเปลี่ยนตาม
 * ส่วนค่าที่ผู้ใช้เคยแก้เอง (ไม่ตรง) คงไว้ ไม่คำนวณทับ
 */
function resetWithdrawFields(amount, currency) {
    const amountInput = document.getElementById('stkWithdrawAmount');
    const currencyInput = document.getElementById('stkWithdrawCurrency');
    const hasSaved = amount != null;
    amountInput.value = hasSaved ? Number(amount).toFixed(2) : '';
    currencyInput.value = currency || defaultWithdrawCurrency();
    const isCustom = hasSaved && (Math.abs(Number(amount) - defaultWithdrawAmount()) >= 0.005
        || currencyInput.value !== defaultWithdrawCurrency());
    amountInput.dataset.edited = isCustom ? '1' : '';
}

/**
 * แสดงส่วน "เงินจากการขายนี้" เฉพาะการขาย และช่องยอดถอนเฉพาะเมื่อเลือกถอนออก
 * ยอดและสกุลที่ถอนตามตัวเลข ตลาด และสกุลของรายการที่พิมพ์ จนกว่าผู้ใช้จะแก้ช่องถอนเอง
 */
function syncProceedsFields() {
    const isSell = stockSide() === 'sell';
    const isWithdraw = isSell && proceedsChoice() === 'withdraw';
    document.getElementById('stkProceeds').hidden = !isSell;
    document.getElementById('stkWithdrawFields').hidden = !isWithdraw;

    const amountInput = document.getElementById('stkWithdrawAmount');
    if (!isWithdraw || amountInput.dataset.edited === '1') return;
    amountInput.value = defaultWithdrawAmount().toFixed(2);
    document.getElementById('stkWithdrawCurrency').value = defaultWithdrawCurrency();
}

/** ผู้ใช้แก้ยอดหรือสกุลที่ถอนเอง: หยุดคำนวณทับทั้งสองช่อง */
function markWithdrawEdited() {
    document.getElementById('stkWithdrawAmount').dataset.edited = '1';
}

function openAddStock() {
    editingStockId = null;
    document.getElementById('stockModalTitle').textContent = 'บันทึกรายการหุ้น';
    document.getElementById('editStockId').value = '';
    document.getElementById('stkTicker').value   = '';
    document.getElementById('stkMarket').value   = 'US';
    setStockSide('buy');
    document.getElementById('stkCurrency').value = 'USD';
    document.getElementById('stkQty').value      = '';
    document.getElementById('stkPrice').value    = '';
    document.getElementById('stkFee').value      = 0;
    document.getElementById('stkDate').value     = todayISO();
    document.getElementById('stkNotes').value    = '';
    document.getElementById('deleteStockBtn').hidden = true;
    setProceedsChoice('reinvest');
    resetWithdrawFields(null, null);
    syncProceedsFields();
    stkError('');
    openModal('stockModal');
}

function openEditStock(id) {
    const t = stockTxns.find(x => x.id === id);
    if (!t) return;
    editingStockId = id;
    document.getElementById('stockModalTitle').textContent = 'แก้ไขรายการหุ้น';
    document.getElementById('editStockId').value = id;
    document.getElementById('stkTicker').value   = t.ticker;
    document.getElementById('stkMarket').value   = t.market;
    setStockSide(t.side);
    document.getElementById('stkCurrency').value = t.currency;
    document.getElementById('stkQty').value      = t.quantity;
    document.getElementById('stkPrice').value    = t.price;
    document.getElementById('stkFee').value      = t.fee;
    document.getElementById('stkDate').value     = t.txn_date;
    document.getElementById('stkNotes').value    = t.notes || '';
    document.getElementById('deleteStockBtn').hidden = false;
    // รายการขายเก่าไม่มีตัวเลือก: ไม่ติ๊กให้ (EDGE-11) ส่วนรายการซื้อที่เปลี่ยนเป็นขาย เริ่มที่ลงทุนต่อ
    setProceedsChoice(t.side === 'sell' ? t.proceeds_action : 'reinvest');
    resetWithdrawFields(t.withdraw_amount, t.withdraw_currency);
    syncProceedsFields();
    stkError('');
    openModal('stockModal');
}

function onStkMarketChange() {
    const m = document.getElementById('stkMarket').value;
    const cur = document.getElementById('stkCurrency');
    if (!cur.value || ['USD', 'THB'].includes(cur.value)) {
        cur.value = m === 'SET' ? 'THB' : (m === 'US' ? 'USD' : cur.value || 'USD');
    }
    syncProceedsFields();   // สกุลที่ถอนตามสกุลของรายการ (หุ้น SET = THB)
}

async function saveStock() {
    const body = {
        ticker:   document.getElementById('stkTicker').value.trim().toUpperCase(),
        market:   document.getElementById('stkMarket').value,
        side:     stockSide(),
        quantity: document.getElementById('stkQty').value,
        price:    document.getElementById('stkPrice').value,
        fee:      document.getElementById('stkFee').value || 0,
        currency: document.getElementById('stkCurrency').value.trim().toUpperCase(),
        txn_date: document.getElementById('stkDate').value,
        notes:    document.getElementById('stkNotes').value,
    };

    if (!body.ticker || !/^[A-Z0-9.\-]{1,20}$/.test(body.ticker)) { stkError('ชื่อหุ้น (Ticker) ไม่ถูกต้อง ใช้ตัวอักษรอังกฤษ ตัวเลข จุด หรือขีด'); return; }
    if (!body.quantity || parseFloat(body.quantity) <= 0) { stkError('ใส่จำนวนหุ้นที่มากกว่า 0'); return; }
    if (body.price === '' || parseFloat(body.price) < 0) { stkError('ใส่ราคาต่อหุ้น'); return; }
    if (!body.txn_date) { stkError('เลือกวันที่ก่อน'); return; }
    if (!/^[A-Z]{3}$/.test(body.currency)) { stkError('สกุลเงินต้องเป็นรหัส 3 ตัวอักษร เช่น USD, THB'); return; }

    if (body.side === 'sell') {
        body.proceeds_action = proceedsChoice();
        if (body.proceeds_action === 'withdraw') {
            body.withdraw_amount = document.getElementById('stkWithdrawAmount').value;
            body.withdraw_currency = document.getElementById('stkWithdrawCurrency').value;
            if (!(parseFloat(body.withdraw_amount) > 0)) { stkError('ใส่ยอดที่ถอนออกให้มากกว่า 0'); return; }
        }
    }

    try {
        const url = editingStockId ? BASE_URL + '/api/stocks/' + editingStockId : BASE_URL + '/api/stocks';
        await apiFetch(url, { method: editingStockId ? 'PUT' : 'POST', body: JSON.stringify(body) });
        closeModal('stockModal');
        // การขายแบบถอนออกเพิ่ม/แก้/ลบรายการในแท็บเงินลงทุนด้วย
        await Promise.all([loadStockPortfolio(), loadStockTransactions(), loadCapitalFlows()]);
        const year = document.getElementById('stkChartYear')?.value;
        if (year) await loadStockChart(year);
        toast('บันทึกรายการแล้ว');
    } catch (err) {
        stkError(err.message || 'บันทึกไม่สำเร็จ ลองอีกครั้ง');
    }
}

async function deleteStock() {
    if (!editingStockId || !await confirmAction('ลบรายการนี้แล้วกู้คืนไม่ได้ และกำไรขาดทุนของหุ้นตัวนี้จะคำนวณใหม่', 'ลบรายการ', 'ลบรายการนี้?')) return;
    try {
        await apiFetch(BASE_URL + '/api/stocks/' + editingStockId, { method: 'DELETE' });
        closeModal('stockModal');
        await Promise.all([loadStockPortfolio(), loadStockTransactions(), loadCapitalFlows()]);
        const year = document.getElementById('stkChartYear')?.value;
        if (year) await loadStockChart(year);
        toast('ลบรายการแล้ว');
    } catch (err) {
        toast(err.message || 'ลบไม่สำเร็จ ลองอีกครั้ง', 'danger');
    }
}
