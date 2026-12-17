import Charts
import SwiftUI

/// Dealership figures: the dashboard tiles, actions on aging stock and stock by make.
struct OverviewView: View {
    @Environment(SessionStore.self) private var session
    var openAging: () -> Void

    @State private var summary: Summary?
    @State private var facets: [MakeFacet] = []
    @State private var error: String?

    var body: some View {
        NavigationStack {
            content
                .navigationTitle(session.selectedDealership?.name ?? "Overview")
                .toolbar { DealershipMenu() }
                .refreshable { await load() }
                .task(id: session.selectedDealershipId) { await load() }
        }
    }

    @ViewBuilder private var content: some View {
        if let error, summary == nil {
            ErrorBanner(message: error) { Task { await load() } }
        } else if let s = summary {
            ScrollView {
                VStack(alignment: .leading, spacing: 20) {
                    tiles(s)
                    if s.agingWithoutAction > 0 {
                        Button(action: openAging) {
                            Label("\(s.agingWithoutAction) aging vehicles have no action yet", systemImage: "exclamationmark.circle.fill")
                                .frame(maxWidth: .infinity, alignment: .leading)
                        }
                        .buttonStyle(.borderedProminent)
                        .tint(.orange)
                        .accessibilityIdentifier("reviewAging")
                    }
                    actionsChart(s)
                    makesChart
                    Text("As of \(s.asOf). A vehicle is aging after \(s.agingThresholdDays) days in stock.")
                        .font(.footnote).foregroundStyle(.secondary)
                }
                .padding()
            }
        } else {
            ProgressView()
        }
    }

    private func tiles(_ s: Summary) -> some View {
        LazyVGrid(columns: [GridItem(.adaptive(minimum: 150), spacing: 12)], spacing: 12) {
            StatTile(title: "Vehicles in stock", value: s.totalVehicles.formatted(), symbol: "car.2")
            StatTile(title: "Stock value", value: Format.compactMoney(s.totalStockValue),
                     caption: Format.money(s.totalStockValue), symbol: "sterlingsign.circle")
            StatTile(title: "Aging vehicles", value: s.agingVehicles.formatted(),
                     caption: "\(s.agingShare.formatted(.percent.precision(.fractionLength(0)))) of stock",
                     symbol: "clock.badge.exclamationmark", tint: .orange)
            StatTile(title: "Aging stock value", value: Format.compactMoney(s.agingStockValue),
                     caption: Format.money(s.agingStockValue), symbol: "banknote", tint: .orange)
            StatTile(title: "Aging, no action", value: s.agingWithoutAction.formatted(),
                     caption: "Need a decision", symbol: "exclamationmark.circle", tint: .red)
            StatTile(title: "Oldest vehicle", value: s.oldestDaysInStock.map { "\($0) days" } ?? "–",
                     symbol: "hourglass", tint: .purple)
        }
    }

    private func actionsChart(_ s: Summary) -> some View {
        let rows = s.actionsByStatus
            .map { (label: $0.key == VehicleFilter.noAction ? "No action yet" : Format.label($0.key), count: $0.value, none: $0.key == VehicleFilter.noAction) }
            .sorted { $0.count > $1.count }
        return GroupBox("Actions on aging stock") {
            if rows.isEmpty {
                Text("No aging vehicles.").foregroundStyle(.secondary).frame(maxWidth: .infinity)
            } else {
                Chart(rows, id: \.label) { row in
                    BarMark(x: .value("Vehicles", row.count), y: .value("Action", row.label))
                        .foregroundStyle(row.none ? Color.red.gradient : Color.accentColor.gradient)
                        .annotation(position: .trailing) {
                            Text("\(row.count)").font(.caption2.monospacedDigit()).foregroundStyle(.secondary)
                        }
                }
                .chartXAxis(.hidden)
                .frame(height: CGFloat(rows.count) * 30 + 10)
            }
        }
    }

    @ViewBuilder private var makesChart: some View {
        if !facets.isEmpty {
            GroupBox("Stock by make") {
                Chart(facets) { f in
                    BarMark(x: .value("Make", f.make), y: .value("Vehicles", f.count))
                        .foregroundStyle(Color.accentColor.gradient)
                }
                .frame(height: 180)
            }
        }
    }

    private func load() async {
        guard let id = session.selectedDealershipId else { return }
        async let s = session.call { try await $0.summary(dealership: id, filter: VehicleFilter()) }
        async let f = session.call { try await $0.facets(dealership: id) }
        let (sr, fr) = await (s, f)
        switch sr {
        case .success(let value): summary = value; error = nil
        case .failure(let e) where !(e is CancellationError): error = e.localizedDescription
        default: break
        }
        if case .success(let value) = fr { facets = value }
    }
}
