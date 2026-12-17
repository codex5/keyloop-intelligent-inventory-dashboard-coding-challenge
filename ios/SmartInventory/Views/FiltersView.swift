import SwiftUI

/// Same filters as the web dashboard: make, model, age range, action and sort.
struct FiltersView: View {
    @Binding var filter: VehicleFilter
    let facets: [MakeFacet]
    /// On the aging tab every vehicle is aging, so the toggle is hidden.
    var agingFixed = false

    @Environment(\.dismiss) private var dismiss
    @State private var draft = VehicleFilter()
    @State private var minAge = ""
    @State private var maxAge = ""

    private var models: [String] {
        guard let make = draft.make else { return [] }
        return facets.first { $0.make == make }?.models ?? []
    }

    var body: some View {
        NavigationStack {
            Form {
                Section("Vehicle") {
                    Picker("Make", selection: $draft.make) {
                        Text("Any").tag(String?.none)
                        ForEach(facets) { Text("\($0.make) (\($0.count))").tag(Optional($0.make)) }
                    }
                    .onChange(of: draft.make) { if !models.contains(draft.model ?? "") { draft.model = nil } }
                    Picker("Model", selection: $draft.model) {
                        Text("Any").tag(String?.none)
                        ForEach(models, id: \.self) { Text($0).tag(Optional($0)) }
                    }
                    .disabled(draft.make == nil)
                }

                Section("Days in stock") {
                    TextField("Minimum", text: $minAge).keyboardType(.numberPad)
                    TextField("Maximum", text: $maxAge).keyboardType(.numberPad)
                    if !agingFixed {
                        Toggle("Aging stock only", isOn: $draft.agingOnly)
                            .accessibilityIdentifier("agingOnly")
                    }
                }

                Section("Action") {
                    Picker("Current action", selection: $draft.actionStatus) {
                        Text("Any").tag(String?.none)
                        Text("No action yet").tag(Optional(VehicleFilter.noAction))
                        ForEach(ActionStatus.allCases) { Text($0.label).tag(Optional($0.rawValue)) }
                    }
                }

                Section("Sort") {
                    Picker("Sort by", selection: $draft.sort) {
                        ForEach(SortOrder.allCases) { Text($0.label).tag($0) }
                    }
                }
            }
            .navigationTitle("Filters")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .topBarLeading) {
                    Button("Reset") {
                        draft = VehicleFilter()
                        minAge = ""; maxAge = ""
                    }
                }
                ToolbarItem(placement: .confirmationAction) {
                    Button("Apply") {
                        draft.minAgeDays = Int(minAge)
                        draft.maxAgeDays = Int(maxAge)
                        filter = draft
                        dismiss()
                    }
                    .bold()
                    .accessibilityIdentifier("applyFilters")
                }
            }
            .onAppear {
                draft = filter
                minAge = filter.minAgeDays.map(String.init) ?? ""
                maxAge = filter.maxAgeDays.map(String.init) ?? ""
            }
        }
    }
}
