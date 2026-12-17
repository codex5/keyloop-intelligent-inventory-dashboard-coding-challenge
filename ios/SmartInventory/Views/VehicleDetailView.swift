import SwiftUI

struct VehicleDetailView: View {
    @Environment(SessionStore.self) private var session
    @State var vehicle: Vehicle
    /// Tells the list about the updated vehicle after an action is logged.
    var onChange: (Vehicle) -> Void = { _ in }

    @State private var actions: [VehicleAction] = []
    @State private var loadingActions = true
    @State private var error: String?
    @State private var showLogAction = false

    var body: some View {
        List {
            Section {
                VStack(alignment: .leading, spacing: 6) {
                    Text(vehicle.title).font(.title2.bold())
                    HStack {
                        Text(Format.money(vehicle.listPrice)).font(.title3.monospacedDigit())
                        Spacer()
                        AgeBadge(days: vehicle.daysInStock, isAging: vehicle.isAging)
                    }
                    if vehicle.isAging {
                        Label("Aging stock: in stock for \(vehicle.daysInStock) days", systemImage: "clock.badge.exclamationmark")
                            .font(.subheadline).foregroundStyle(.orange)
                    }
                }
                .padding(.vertical, 4)
            }

            Section("Details") {
                LabeledContent("VIN", value: vehicle.vin).textSelection(.enabled)
                if let trim = vehicle.trim { LabeledContent("Trim", value: trim) }
                if let colour = vehicle.colour { LabeledContent("Colour", value: colour) }
                LabeledContent("Mileage", value: Format.miles(vehicle.mileage))
                LabeledContent("Stocked on", value: vehicle.stockedOn)
                LabeledContent("Status", value: vehicle.statusLabel)
            }

            Section {
                if let current = vehicle.currentAction {
                    ActionRow(action: current, isCurrent: true)
                } else {
                    Text(vehicle.isAging ? "No action logged yet." : "Actions can be logged once a vehicle is aging.")
                        .foregroundStyle(.secondary)
                }
                if vehicle.isAging {
                    Button {
                        showLogAction = true
                    } label: {
                        Label("Log action", systemImage: "square.and.pencil")
                    }
                    .accessibilityIdentifier("logAction")
                }
            } header: {
                Text("Current action")
            }

            Section("History") {
                if loadingActions {
                    ProgressView()
                } else if let error {
                    Text(error).foregroundStyle(.red)
                } else if actions.isEmpty {
                    Text("No actions yet.").foregroundStyle(.secondary)
                } else {
                    ForEach(actions) { ActionRow(action: $0) }
                }
            }
        }
        .navigationTitle(vehicle.model)
        .navigationBarTitleDisplayMode(.inline)
        .refreshable { await load() }
        .task { await load() }
        .sheet(isPresented: $showLogAction) {
            LogActionView(vehicle: vehicle) { _ in
                Task { await load(); onChange(vehicle) }
            }
            .presentationDetents([.large])
        }
    }

    private func load() async {
        let dealership = vehicle.dealershipId, id = vehicle.id
        async let v = session.call { try await $0.vehicle(dealership: dealership, id: id) }
        async let a = session.call { try await $0.actions(dealership: dealership, vehicle: id) }
        let (vr, ar) = await (v, a)
        if case .success(let value) = vr { vehicle = value }
        switch ar {
        case .success(let value): actions = value.sorted { $0.createdAt > $1.createdAt }; error = nil
        case .failure(let e) where !(e is CancellationError): error = e.localizedDescription
        default: break
        }
        loadingActions = false
    }
}

struct ActionRow: View {
    let action: VehicleAction
    var isCurrent = false

    var body: some View {
        VStack(alignment: .leading, spacing: 4) {
            HStack {
                ActionChip(status: action.status)
                Spacer()
                Text(action.createdAt, format: .dateTime.day().month(.abbreviated).year().hour().minute())
                    .font(.caption).foregroundStyle(.secondary)
            }
            if let note = action.note, !note.isEmpty {
                Text(note).font(.body)
            }
            Text("By \(action.createdBy) at \(action.daysInStockAtAction) days in stock")
                .font(.caption).foregroundStyle(.secondary)
        }
        .padding(.vertical, 2)
    }
}

/// Logs a proposed action. One idempotency key per sheet, so tapping Save again
/// after a timeout does not log the action twice.
struct LogActionView: View {
    @Environment(SessionStore.self) private var session
    @Environment(\.dismiss) private var dismiss
    let vehicle: Vehicle
    var onSaved: (VehicleAction) -> Void

    @State private var status: ActionStatus = .priceReductionPlanned
    @State private var note = ""
    @State private var saving = false
    @State private var error: String?
    @State private var idempotencyKey = UUID().uuidString

    var body: some View {
        NavigationStack {
            Form {
                Section {
                    LabeledContent(vehicle.title, value: "\(vehicle.daysInStock) days")
                }
                Section("Proposed action") {
                    Picker("Action", selection: $status) {
                        ForEach(ActionStatus.allCases) { s in
                            Label(s.label, systemImage: s.symbol).tag(s)
                        }
                    }
                    .pickerStyle(.inline)
                    .labelsHidden()
                    .accessibilityIdentifier("actionPicker")
                }
                Section {
                    TextField("For example: drop 5% this weekend", text: $note, axis: .vertical)
                        .lineLimit(3...6)
                        .accessibilityIdentifier("note")
                } header: {
                    Text("Note (optional)")
                } footer: {
                    Text("\(note.count)/2000")
                }
                if let error {
                    Section { Text(error).foregroundStyle(.red) }
                }
            }
            .navigationTitle("Log action")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) { Button("Cancel") { dismiss() } }
                ToolbarItem(placement: .confirmationAction) {
                    if saving {
                        ProgressView()
                    } else {
                        Button("Save") { Task { await save() } }
                            .bold()
                            .disabled(note.count > 2000)
                            .accessibilityIdentifier("saveAction")
                    }
                }
            }
            .onChange(of: status) { idempotencyKey = UUID().uuidString }
            .onChange(of: note) { idempotencyKey = UUID().uuidString }
        }
    }

    private func save() async {
        saving = true
        error = nil
        defer { saving = false }
        let trimmed = note.trimmingCharacters(in: .whitespacesAndNewlines)
        let (d, v, s, key) = (vehicle.dealershipId, vehicle.id, status, idempotencyKey)
        switch await session.call({ try await $0.logAction(dealership: d, vehicle: v, status: s, note: trimmed, idempotencyKey: key) }) {
        case .success(let action):
            onSaved(action)
            dismiss()
        case .failure(let e):
            error = e.localizedDescription
        }
    }
}
