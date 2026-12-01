// =====================================================
// settings-stock-keys.js — Settings: stock price and stock AI keys
// Loaded after settings.js; classic scripts, so $ and $$ are local here.
// =====================================================
(function () {
    'use strict';
    const $ = (s, c) => (c || document).querySelector(s);
    const $$ = (s, c) => Array.from((c || document).querySelectorAll(s));

    // ---------- Stock API keys ----------
    const STOCK_PROVIDERS = [
        { id: 'finnhub',      label: 'Finnhub',       help: 'ฟรี 60 req/min รองรับ US + SET (.BK)' },
        { id: 'fmp',          label: 'Financial Modeling Prep (FMP)', help: 'ฟรีแบบจำกัดจำนวนครั้งต่อวัน · หุ้นสหรัฐ' },
        { id: 'alpaca',       label: 'Alpaca',        help: 'ใส่เป็น KEY_ID:SECRET · หุ้นสหรัฐเท่านั้น' },
        { id: 'alphavantage', label: 'Alpha Vantage', help: 'ฟรี 25 req/day' },
        { id: 'twelvedata',   label: 'Twelve Data',   help: 'ฟรี 800 req/day' },
        { id: 'marketaux',    label: 'Marketaux',     help: 'ข่าวหุ้น · สมัครฟรีที่ marketaux.com' },
        { id: 'fred',         label: 'FRED (St. Louis Fed)', help: 'ข้อมูลเศรษฐกิจสหรัฐ · ขอคีย์ที่ fred.stlouisfed.org/docs/api/api_key.html' },
        { id: 'bot',          label: 'ธนาคารแห่งประเทศไทย (BOT)', help: 'อัตราแลกเปลี่ยน USD/THB · สมัครที่ apiportal.bot.or.th' },
    ];

    async function loadStockKeys() {
        const container = $('#stockKeysList');
        if (!container) return;
        try {
            const data = await apiFetch(BASE_URL + '/api/stocks/keys');
            const existing = data.keys || {};
            container.innerHTML = STOCK_PROVIDERS.map(p => {
                const info = existing[p.id] || { set: false, masked: '', updated_at: null };
                const statusClass = info.set ? 'set' : '';
                const statusText = info.set
                    ? ('ตั้งค่าแล้ว · ' + (info.masked || '') + (info.updated_at ? ' · อัปเดต ' + info.updated_at : ''))
                    : 'ยังไม่ได้ตั้ง';
                return `
                <div class="stock-key-row" data-provider="${p.id}">
                    <div>
                        <div class="stock-key-provider">${p.label}</div>
                        <div class="stock-key-status ${statusClass}">${escHtml(statusText)}</div>
                        <div class="key-help">${escHtml(p.help)}</div>
                    </div>
                    <input type="password" class="form-control" placeholder="${info.set ? 'กรอกเพื่อเปลี่ยน' : 'API key'}" data-key-input="${p.id}">
                    <div class="stock-key-actions">
                        <button class="btn btn-primary btn-sm" data-key-act="save" data-provider="${p.id}">บันทึก</button>
                        <button class="btn btn-ghost btn-sm" data-key-act="test" data-provider="${p.id}">ทดสอบ</button>
                        ${info.set ? `<button class="btn btn-sm btn-danger" data-key-act="delete" data-provider="${p.id}">ลบ</button>` : ''}
                    </div>
                </div>`;
            }).join('');
        } catch (err) {
            container.innerHTML = '<div class="alert alert-danger" role="alert">โหลดไม่สำเร็จ: ' + escHtml(err.message || '') + '</div>';
        }
    }

    async function saveStockKey(provider) {
        const input = document.querySelector(`[data-key-input="${provider}"]`);
        const apiKey = (input?.value || '').trim();
        try {
            const res = await apiFetch(BASE_URL + '/api/stocks/keys', {
                method: 'POST',
                body: JSON.stringify({ provider, api_key: apiKey })
            });
            if (input) input.value = '';
            toast(res.deleted ? 'ลบแล้ว' : 'บันทึกแล้ว');
            await loadStockKeys();
        } catch (err) { toast(err.message || 'บันทึกไม่สำเร็จ', 'danger'); }
    }

    async function testStockKey(provider) {
        const input = document.querySelector(`[data-key-input="${provider}"]`);
        const apiKey = (input?.value || '').trim();
        try {
            const res = await apiFetch(BASE_URL + '/api/stocks/keys/test', {
                method: 'POST',
                body: JSON.stringify({ provider, api_key: apiKey })
            });
            toast(res.message || 'Key ใช้งานได้');
        } catch (err) { toast(err.message || 'ทดสอบไม่ผ่าน', 'danger'); }
    }

    async function deleteStockKey(provider) {
        if (!await confirmAction('ลบ API key ของ ' + provider + '?', 'ลบ')) return;
        try {
            await apiFetch(BASE_URL + '/api/stocks/keys/' + encodeURIComponent(provider), { method: 'DELETE' });
            toast('ลบแล้ว');
            await loadStockKeys();
        } catch (err) { toast(err.message || 'ลบไม่สำเร็จ', 'danger'); }
    }

    // ---------- Stock AI keys ----------
    const STOCK_AI_PROVIDERS = [
        { id: 'gemini',    label: 'Google Gemini (แนะนำ)',  help: 'สมัครใช้งานฟรีที่ Google AI Studio คุ้มค่าและเร็วที่สุด' },
        { id: 'openai',    label: 'OpenAI (ChatGPT)',      help: 'ผู้ให้บริการยอดนิยม เช่น gpt-4o-mini' },
        { id: 'anthropic', label: 'Anthropic Claude',      help: 'ผู้ให้บริการประสิทธิภาพสูง เช่น Claude 3.5 Sonnet' },
        { id: 'kimi',      label: 'Moonshot Kimi AI',      help: 'ผู้ให้บริการโมเดล Kimi AI ยอดนิยม (รองรับ moonshot-v1)' },
        { id: 'openrouter', label: 'OpenRouter.ai',         help: 'เข้าถึง LLM ทุกค่ายด้วย API เดียว เช่น Gemini, Claude, GPT' },
        { id: 'custom',    label: 'OpenAI compatible (ใส่ URL เอง)', help: 'ใช้ได้กับทุกเซิร์ฟเวอร์ที่พูดภาษา OpenAI chat completions เช่น Ollama, LM Studio, vLLM, LiteLLM' }
    ];

    // ค่าที่โหลดล่าสุดของแต่ละเจ้า ใช้ส่ง model/base_url เดิมกลับไปเพื่อไม่ให้ถูกเขียนทับ
    let stockAiSaved = {};

    async function loadStockAiKeys() {
        const container = $('#stockAiKeysList');
        if (!container) return;
        try {
            const data = await apiFetch(BASE_URL + '/api/ai/keys');
            const existing = data.keys || {};
            stockAiSaved = existing;
            container.innerHTML = STOCK_AI_PROVIDERS.map(p => {
                const info = existing[p.id] || { set: false, masked: '', updated_at: null };
                const statusClass = info.set ? 'set' : '';
                const statusText = info.set
                    ? ('ตั้งค่าแล้ว · ' + (info.masked || '') + (info.updated_at ? ' · อัปเดต ' + info.updated_at : ''))
                    : 'ยังไม่ได้ตั้ง';
                
                let borderColor = '#8b5cf6'; // default gemini purple
                if (p.id === 'openai') borderColor = '#10b981'; // openai green
                else if (p.id === 'anthropic') borderColor = '#f97316'; // anthropic orange
                else if (p.id === 'kimi') borderColor = '#06b6d4'; // kimi cyan
                else if (p.id === 'openrouter') borderColor = '#6366f1'; // openrouter indigo
                else if (p.id === 'custom') borderColor = '#ec4899'; // custom pink

                // แถว custom มีช่อง URL และชื่อโมเดลของตัวเอง
                const extraFields = p.id === 'custom'
                    ? `<div class="stock-key-extra">
                        <div class="form-group">
                            <label class="form-label" for="stockAiBaseUrl_custom">URL</label>
                            <input type="text" class="form-control" id="stockAiBaseUrl_custom" placeholder="https://example.com/v1" data-ai-base-input="custom" aria-label="URL ของ OpenAI compatible (ใส่ URL เอง)" value="${escHtml(info.base_url || '')}">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="stockAiModel_custom">ชื่อโมเดล (จำเป็น)</label>
                            <input type="text" class="form-control" id="stockAiModel_custom" placeholder="เช่น llama3.2" data-ai-model-input="custom" required aria-label="ชื่อโมเดลของ OpenAI compatible (ใส่ URL เอง)" value="${escHtml(info.model || '')}">
                        </div>
                    </div>`
                    : '';

                return `
                <div class="stock-key-row" data-provider="${p.id}"${p.id === 'custom' ? ` style="border-left: 3px solid ${borderColor}; padding-left: var(--space-3);"` : ''}>
                    <div>
                        <div class="stock-key-provider">${p.label}</div>
                        <div class="stock-key-status ${statusClass}">${escHtml(statusText)}</div>
                        <div class="key-help">${escHtml(p.help)}</div>
                    </div>
                    <input type="password" class="form-control" placeholder="${info.set ? 'กรอกเพื่อเปลี่ยน' : 'API key'}" data-ai-key-input="${p.id}">
                    ${extraFields}
                    <div class="stock-key-actions">
                        <button class="btn btn-primary btn-sm" data-ai-key-act="save" data-provider="${p.id}">บันทึก</button>
                        <button class="btn btn-ghost btn-sm" data-ai-key-act="test" data-provider="${p.id}">ทดสอบ</button>
                        ${info.set ? `<button class="btn btn-sm btn-danger" data-ai-key-act="delete" data-provider="${p.id}">ลบ</button>` : ''}
                    </div>
                </div>`;
            }).join('');
        } catch (err) {
            container.innerHTML = '<div class="alert alert-danger" role="alert">โหลดไม่สำเร็จ: ' + escHtml(err.message || '') + '</div>';
        }
    }

    /**
     * ค่า URL/โมเดลที่จะส่งไป: แถวที่พิมพ์เองก่อน ไม่มีช่องก็ใช้ค่าที่บันทึกไว้
     * (แถวปกติไม่มีช่อง จะส่งค่าที่โหลดมากลับไปเพื่อไม่ให้ model/base_url ถูกล้าง)
     */
    function stockAiEndpoint(provider) {
        const baseInput = document.querySelector(`[data-ai-base-input="${provider}"]`);
        const modelInput = document.querySelector(`[data-ai-model-input="${provider}"]`);
        const saved = stockAiSaved[provider] || {};
        return {
            base_url: baseInput ? baseInput.value.trim() : (saved.base_url || ''),
            model: modelInput ? modelInput.value.trim() : (saved.model || ''),
        };
    }

    /** body ของการบันทึก/ทดสอบ: คีย์บวก URL/โมเดลที่แถวนี้ใช้ */
    function stockAiBody(provider, apiKey) {
        const body = { provider, api_key: apiKey };
        const endpoint = stockAiEndpoint(provider);
        if (endpoint.base_url) body.base_url = endpoint.base_url;
        if (endpoint.model) body.model = endpoint.model;
        return body;
    }

    async function saveStockAiKey(provider) {
        const input = document.querySelector(`[data-ai-key-input="${provider}"]`);
        const apiKey = (input?.value || '').trim();
        try {
            const res = await apiFetch(BASE_URL + '/api/ai/keys', {
                method: 'POST',
                body: JSON.stringify(stockAiBody(provider, apiKey))
            });
            if (input) input.value = '';
            toast(res.deleted ? 'ลบแล้ว' : 'บันทึกแล้ว');
            await loadStockAiKeys();
        } catch (err) { toast(err.message || 'บันทึกไม่สำเร็จ', 'danger'); }
    }

    async function testStockAiKey(provider) {
        const input = document.querySelector(`[data-ai-key-input="${provider}"]`);
        const apiKey = (input?.value || '').trim();
        try {
            const res = await apiFetch(BASE_URL + '/api/ai/keys/test', {
                method: 'POST',
                body: JSON.stringify(stockAiBody(provider, apiKey))
            });
            toast(res.message || 'Key ใช้งานได้');
        } catch (err) { toast(err.message || 'ทดสอบไม่ผ่าน', 'danger'); }
    }

    async function deleteStockAiKey(provider) {
        if (!await confirmAction('ลบ API key ของ ' + provider + '?', 'ลบ')) return;
        try {
            await apiFetch(BASE_URL + '/api/ai/keys/' + encodeURIComponent(provider), { method: 'DELETE' });
            toast('ลบแล้ว');
            await loadStockAiKeys();
        } catch (err) { toast(err.message || 'ลบไม่สำเร็จ', 'danger'); }
    }

    function initStockKeys() {
        // Delegated click handler for stock price keys
        document.addEventListener('click', e => {
            const btn = e.target.closest('[data-key-act]');
            if (!btn) return;
            if (!btn.closest('#stockKeysList')) return;
            const act = btn.dataset.keyAct;
            const provider = btn.dataset.provider;
            if (act === 'save')   saveStockKey(provider);
            else if (act === 'test')   testStockKey(provider);
            else if (act === 'delete') deleteStockKey(provider);
        });

        // Delegated click handler for AI keys
        document.addEventListener('click', e => {
            const btn = e.target.closest('[data-ai-key-act]');
            if (!btn) return;
            const act = btn.dataset.aiKeyAct;
            const provider = btn.dataset.provider;
            if (act === 'save')   saveStockAiKey(provider);
            else if (act === 'test')   testStockAiKey(provider);
            else if (act === 'delete') deleteStockAiKey(provider);
        });

        onSettingsTab('stock-api', () => {
            loadStockKeys();
            loadStockAiKeys();
        });
    }


    document.addEventListener('DOMContentLoaded', () => {
        initStockKeys();
    });
})();
