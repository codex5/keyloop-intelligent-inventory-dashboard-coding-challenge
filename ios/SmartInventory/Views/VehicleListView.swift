import SwiftUI

/// Paged vehicle list with filters. `.aging` uses /aging-stock (only vehicles past the threshold).
struct VehicleListView: View {
    enum Mode { case all, aging }

    @Environment(SessionStore.self) private var session
    let mode: Mode

    @State private var filter = VehicleFilter()
    @State private var items: [Vehicle] = []
    @State private var total = 0
    @State private var page = 0
    @State private var summary: Summary?
    @State private var facets: [MakeFacet] = []
    @State private var loading = false
    @State private var error: String?
    @State private var showFilters = false
    @State private var path: [Vehicle] = []

    private var title: String { mode == .aging ? "Aging stock" : "Vehicles" }
    private var hasMore: Bool { items.count < total }
    private var reloadKey: String { "\(session.selectedDealershipId ?? 0)|\(filter.queryItems())" }

    var body: some View {
        NavigationStack(path: $path) {
            list
                .navigationTitle(title)
                .navigationDestination(for: Vehicle.self) { v in
                    VehicleDetailView(vehicle: v) { updated in replace(updated) }
                }
                .toolbar {
                    DealershipMenu()
                    ToolbarItem(placement: .topBarTrailing) {
                        Button { showFilters = true } label: {
                            Label("Filters", systemImage: filter.activeCount > 0
                                  ? "line.3.horizontal.decrease.circle.fill" : "line.3.horizontal.decrease.circle")
                        }
                        .badge(filter.activeCount)
                        .accessibilityIdentifier("filters")
                    }
                }
                .sheet(isPresented: $showFilters) {
                    FiltersView(filter: $filter, facets: facets, agingFixed: mode == .aging)
                        .presentationDetents([.medium, .large])
                }
                .refreshable { await reload() }
                .task(id: reloadKey) { await reload() }
                .task(id: session.selectedDealershipId) { await loadFacets() }
        }
    }

    @ViewBuilder private var list: some View {
        if let error, items.isEmpty {
            ErrorBanner(message: error) { Task { await reload() } }
        } else {
            List {
                if let s = summary {
                    Section {
                        HStack {
                            metric("\(total)", mode == .aging ? "aging" : "vehicles")
                            Divider()
                            metric(Format.compactMoney(mode == .aging ? s.agingStockValue : s.totalStockValue), "value")
                            Divider()
                            metric("\(s.agingWithoutAction)", "no action", tint: s.agingWithoutAction > 0 ? .red : .secondary)
                        }
                        .frame(maxWidth: .infinity)
                        if filter.isActive {
                            Button("Clear filters", role: .destructive) { filter = VehicleFilter() }
                                .font(.footnote)
                        }
                    }
                }
                Section {
                    ForEach(items) { v in
                        NavigationLink(value: v) { VehicleRow(vehicle: v) }
                            .accessibilityIdentifier("vehicle-\(v.id)")
                            .onAppear { if v.id == items.last?.id { Task { await loadMore() } } }
                    }
                    if loading {
                        HStack { Spacer(); ProgressView(); Spacer() }
                    } else if items.isEmpty {
                        ContentUnavailableView("No vehicles", systemImage: "car",
                                               description: Text(filter.isActive ? "Nothing matches these filters." : "This dealership has no stock."))
                    }
                } footer: {
                    if !items.isEmpty { Text("Showing \(items.count) of \(total)") }
                }
            }
            .listStyle(.insetGrouped)
        }
    }

    private func metric(_ value: String, _ label: String, tint: Color = .primary) -> some View {
        VStack {
            Text(value).font(.headline.monospacedDigit()).foregroundStyle(tint)
            Text(label).font(.caption).foregroundStyle(.secondary)
        }
        .frame(maxWidth: .infinity)
    }

    private var effectiveFilter: VehicleFilter {
        var f = filter
        if mode == .aging { f.agingOnly = true }
        return f
    }

    private func reload() async {
        guard let id = session.selectedDealershipId else { return }
        loading = true
        defer { loading = false }
        let f = effectiveFilter
        async let pageResult = session.call { try await $0.vehicles(dealership: id, filter: f, agingOnly: mode == .aging, page: 1) }
        async let summaryResult = session.call { try await $0.summary(dealership: id, filter: f) }
        let (p, s) = await (pageResult, summaryResult)
        switch p {
        case .success(let value):
            items = value.items; total = value.total; page = 1; error = nil
        case .failure(let e) where !(e is CancellationError):
            error = e.localizedDescription
        default: break
        }
        if case .success(let value) = s { summary = value }
    }

    private func loadMore() async {
        guard hasMore, !loading, let id = session.selectedDealershipId else { return }
        loading = true
        defer { loading = false }
        let f = effectiveFilter, next = page + 1
        if case .success(let value) = await session.call({ try await $0.vehicles(dealership: id, filter: f, agingOnly: mode == .aging, page: next) }) {
            let known = Set(items.map(\.id))
            items += value.items.filter { !known.contains($0.id) }
            total = value.total
            page = next
        }
    }

    private func loadFacets() async {
        guard let id = session.selectedDealershipId else { return }
        if case .success(let value) = await session.call({ try await $0.facets(dealership: id) }) { facets = value }
    }

    /// Keeps the row in step after an action is logged on the detail screen.
    private func replace(_ v: Vehicle) {
        if let i = items.firstIndex(where: { $0.id == v.id }) { items[i] = v }
        Task {
            guard let id = session.selectedDealershipId else { return }
            if case .success(let value) = await session.call({ try await $0.summary(dealership: id, filter: effectiveFilter) }) {
                summary = value
            }
        }
    }
}

extension Vehicle: Hashable {
    func hash(into hasher: inout Hasher) { hasher.combine(id) }
}

struct VehicleRow: View {
    let vehicle: Vehicle

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            HStack(alignment: .firstTextBaseline) {
                Text(vehicle.title).font(.headline)
                Spacer()
                AgeBadge(days: vehicle.daysInStock, isAging: vehicle.isAging)
            }
            HStack {
                Text([vehicle.trim, vehicle.colour].compactMap { $0 }.joined(separator: " · "))
                Spacer()
                Text(Format.money(vehicle.listPrice)).monospacedDigit()
            }
            .font(.subheadline)
            .foregroundStyle(.secondary)
            HStack(spacing: 6) {
                if let action = vehicle.currentAction {
                    ActionChip(status: action.status)
                } else if vehicle.isAging {
                    Label("No action yet", systemImage: "exclamationmark.circle")
                        .font(.caption).foregroundStyle(.red)
                }
                if vehicle.status != "AVAILABLE" {
                    Text(vehicle.statusLabel).font(.caption).foregroundStyle(.secondary)
                }
            }
        }
        .padding(.vertical, 2)
    }
}
