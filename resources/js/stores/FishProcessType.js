import axios from "axios";
import { defineStore } from "pinia";

const _inFlightByStore = new WeakMap();

export const useFishProcessType = defineStore("fish_process_types", {
    state: () => {
        return {
            list: [],
            loading: false,
        };
    },
    actions: {
        addFishProcessType: function (item) {
            if (!item) return;
            const id = Number(item.id);
            if (Number.isFinite(id) && id > 0) {
                const idx = this.list.findIndex((e) => Number(e?.id) === id);
                if (idx !== -1) {
                    this.list.splice(idx, 1, { ...this.list[idx], ...item });
                    return;
                }
            }
            this.list.push(item);
        },
        updateFishProcessType: function (item) {
            if (!item || item.id == null) return;
            const id = Number(item.id);
            if (!Number.isFinite(id)) return;
            const idx = this.list.findIndex((e) => Number(e?.id) === id);
            if (idx !== -1) {
                this.list.splice(idx, 1, { ...this.list[idx], ...item });
            } else {
                this.list.push(item);
            }
        },
        deleteFishProcessType: function (item) {
            const targetId = typeof item === "object" && item !== null ? item.id : item;
            if (targetId == null) return;
            const numId = Number(targetId);
            this.list = this.list.filter((e) =>
                Number.isFinite(numId) ? Number(e?.id) !== numId : e?.id != targetId
            );
        },
        ensureLoaded: async function (force = false) {
            if (!force && Array.isArray(this.list) && this.list.length > 0) {
                return this.list;
            }
            const existing = _inFlightByStore.get(this);
            if (existing) {
                return existing;
            }
            this.loading = true;
            const task = (async () => {
                try {
                    const res = await axios.get("/api/fish-process-types");
                    const items = Array.isArray(res?.data?.fish_process_types)
                        ? res.data.fish_process_types
                        : (Array.isArray(res?.data) ? res.data : []);
                    this.list = items;
                    return this.list;
                } catch (e) {
                    console.warn("[useFishProcessType] ensureLoaded failed:", e);
                    return this.list;
                } finally {
                    this.loading = false;
                    if (_inFlightByStore.get(this) === task) {
                        _inFlightByStore.delete(this);
                    }
                }
            })();
            _inFlightByStore.set(this, task);
            return task;
        },
    },
    getters: {
        getList: (state) => state.list,
    },
});
