window.dahuaConnect = function (device, endpoint, devices) {
    return {
        device, devices, step: 1, busy: false, error: '', existing: '', visible: false,
        draft: '', name: '', cards: [], single: false, expanded: false, created: [], recipient: '',
        people: [], shared: [], search: '', individual: false, current: 0, totalPeople: 0,
        from:'', until:'', modalError:'', loadingId: '', config: '', chooser: false,
        init() {
            if (device) this.connect()
        },
        get connected() { return this.cards.filter(c => c.connected).length },
        get selected() { return this.cards.filter(c => c.selected) },
        get shown() { return this.cards.filter(c => this.expanded || c.connected || this.single) },
        count(n, forms) {
            return n + ' ' + forms[(n % 100 >= 11 && n % 100 <= 14) ? 2 : n % 10 === 1 ? 0 : [2,3,4].includes(n % 10) ? 1 : 2]
        },
        get button() {
            const n = this.selected.length
            return n === 1 ? 'Добавить камеру' : n ? 'Добавить ' + this.count(n, ['камеру', 'камеры', 'камер']) : 'Выберите камеры'
        },
        select(all) {
            this.cards.forEach(c => c.selected = all && c.selectable && (c.connected || !this.connected && c.preview))
        },
        async post(path, body) {
            return fetch(endpoint + '/' + path, {
                method: 'POST', credentials: 'same-origin', redirect: 'error', cache: 'no-store',
                headers: { 'Content-Type': 'application/json', 'Accept':'application/json',
                    'X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content },
                body: JSON.stringify(body)
            })
        },
        async request(path, body) {
            const response = await this.post(path, body)
            const data = await response.json()
            if (response.ok) return data
            if (data.existing) this.existing = data.existing
            if (response.status === 410) { this.release(); this.step = 1 }
            if (response.status === 429) throw Error('Слишком много попыток. Подождите минуту.')
            if ([409,410,422].includes(response.status)) throw Error(data.message)
            throw Error('Обновите страницу и попробуйте ещё раз.')
        },
        fail(e) {
            this.error = e instanceof TypeError || e instanceof SyntaxError ? 'Не удалось связаться с сервером. Повторите попытку.' : e.message
        },
        async connect() {
            if (this.busy) return
            this.busy = true
            this.error = this.existing = ''
            try {
                const fields = this.device ? {device:this.device} : Object.fromEntries(new FormData(this.$refs.form))
                if (!this.device) this.$refs.password.value = ''
                this.visible = false
                const key = JSON.stringify([fields.device,fields.address,fields.scheme,fields.port])
                const result = await this.request('discover', fields)
                const same = key === this.config
                this.config = key
                this.draft = result.draft
                this.people = result.recipients
                if (!same) {
                    this.shared = []
                    this.individual = false
                    this.from = this.until = this.search = ''
                }
                this.single = result.single
                if (!same || this.device) this.name = result.name
                this.cards = result.cards.map(c => {
                    const previous = same && this.cards.find(old => old.number === c.number)
                    return {...c, clients:previous?.clients, title:previous ? previous.title : c.title, selected: c.selectable && (this.single || !!previous?.selected), photo:'', failed:false}
                })
                this.expanded = !this.connected
                this.step = 2
                window.scrollTo(0,0)
                this.loadPhotos(this.draft)
            } catch(e) { this.fail(e) }
            finally { this.busy = false }
        },
        async loadPhotos(id) {
            if (!id || this.loadingId === id) return
            this.loadingId = id
            while (id === this.draft) {
                const card = this.shown.find(c => c.preview && !c.photo && !c.failed)
                if (!card) break
                try {
                    const response = await this.post('preview',{ draft:id, channel:card.number })
                    if (id !== this.draft) return
                    if (response.status === 410) {
                        if (this.busy) return
                        this.release()
                        this.step = 1
                        this.error = (await response.json()).message
                        return
                    }
                    if (!response.ok || response.headers.get('Content-Type') !== 'image/jpeg') throw Error()
                    const blob = await response.blob()
                    if (id === this.draft) card.photo = URL.createObjectURL(blob)
                } catch { card.failed = true }
            }
            if (this.loadingId === id) this.loadingId = ''
        },
        release() {
            this.draft = ''
            this.cards.forEach(c => {
                if (c.photo) URL.revokeObjectURL(c.photo)
                c.photo = ''
            })
        },
        async back() {
            const id = this.draft
            this.release()
            this.error = ''
            this.step = 1
            if (id) await this.post('cancel', {draft:id}).catch(() => {})
            if (this.device) location.assign(this.devices)
        },
        next() {
            if (!this.name.trim() || this.selected.some(c => !c.title.trim())) {
                this.error = 'Заполните названия выбранных камер и устройства.'
                return
            }
            this.error = this.search = ''
            this.current = this.selected[0].number
            if (this.selected.length === 1 && this.individual) {
                this.shared = this.selected[0].clients || this.shared
                this.individual = false
            }
            if (this.individual) this.selected.forEach(c => c.clients ??= [...this.shared])
            this.step = 3
            window.scrollTo(0,0)
        },
        get matches() { return this.people.filter(person => person.name.toLowerCase().includes(this.search.trim().toLowerCase())) },
        get focused() { return this.selected.find(c => c.number === this.current) },
        get chosen() { return this.individual ? this.focused?.clients || [] : this.shared },
        pick(ids) {
            if (this.individual) this.focused.clients = ids
            else this.shared = ids
        },
        togglePerson(id) {
            this.pick(this.chosen.includes(id) ? this.chosen.filter(i => i !== id) : [...this.chosen,id])
        },
        customize() {
            this.individual = !this.individual
            if (this.individual) this.selected.forEach(c => c.clients = [...this.shared])
        },
        async createPerson(event) {
            if (this.busy) return
            this.busy = true
            const form = event.target
            try {
                const person = await this.request('recipient', {draft:this.draft, ...Object.fromEntries(new FormData(form))})
                this.people.unshift(person)
                this.search = ''
                form.reset()
                this.$refs.modal.close()
            } catch(e) { this.modalError = e.message }
            finally { this.busy = false }
        },
        async save(onlyDevice = false, skip = false) {
            if (this.busy || !this.draft) return
            this.busy = true
            this.error = ''
            try {
                const cameras = onlyDevice ? [] : this.selected.map(c => ({number:c.number, name:c.title.trim(), clients:skip ? [] : this.individual ? c.clients : this.shared}))
                if (!this.name.trim() || cameras.some(c => !c.name)) throw Error('Заполните названия выбранных камер и устройства.')
                if (!onlyDevice && (this.from || this.until) && (!this.from || !this.until || this.from === this.until)) throw Error('Укажите разное время начала и окончания.')
                const result = await this.request('save', {draft:this.draft, name:this.single ? cameras[0].name : this.name.trim(), cameras,
                    notify_from:onlyDevice ? null : this.from || null, notify_until:onlyDevice ? null : this.until || null})
                this.name = result.deviceName
                this.totalPeople = result.recipientCount
                this.release()
                this.created = result.created
                this.recipient = result.created[0]?.url
                this.step = 4
                window.scrollTo(0,0)
            } catch(e) { this.fail(e) }
            finally { this.busy = false }
        },
    }
}
