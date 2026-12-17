import SwiftUI

/// Toolbar menu to switch dealership; shown only to users who can see more than one.
struct DealershipMenu: ToolbarContent {
    @Environment(SessionStore.self) private var session

    var body: some ToolbarContent {
        if session.dealerships.count > 1 {
            ToolbarItem(placement: .topBarLeading) {
                Menu {
                    Picker("Dealership", selection: Binding(
                        get: { session.selectedDealershipId ?? 0 },
                        set: { session.selectedDealershipId = $0 }
                    )) {
                        ForEach(session.dealerships) { Text($0.name).tag($0.id) }
                    }
                } label: {
                    Label("Dealership", systemImage: "building.2")
                }
                .accessibilityIdentifier("dealershipMenu")
            }
        }
    }
}

struct StatTile: View {
    let title: String
    let value: String
    var caption: String?
    var symbol: String
    var tint: Color = .accentColor

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            Label(title, systemImage: symbol)
                .font(.caption.weight(.semibold))
                .foregroundStyle(tint)
            Text(value)
                .font(.title2.bold().monospacedDigit())
                .minimumScaleFactor(0.6)
                .lineLimit(1)
            if let caption {
                Text(caption).font(.caption).foregroundStyle(.secondary).lineLimit(2)
            }
        }
        .frame(maxWidth: .infinity, minHeight: 92, alignment: .topLeading)
        .padding(12)
        .background(.background.secondary, in: .rect(cornerRadius: 14))
        .accessibilityElement(children: .combine)
    }
}

struct AgeBadge: View {
    let days: Int
    let isAging: Bool

    var body: some View {
        Text("\(days)d")
            .font(.caption.weight(.semibold).monospacedDigit())
            .padding(.horizontal, 8).padding(.vertical, 3)
            .background(isAging ? Color.orange.opacity(0.2) : Color.secondary.opacity(0.15), in: .capsule)
            .foregroundStyle(isAging ? .orange : .secondary)
            .accessibilityLabel("\(days) days in stock\(isAging ? ", aging" : "")")
    }
}

struct ActionChip: View {
    let status: ActionStatus

    var body: some View {
        Label(status.label, systemImage: status.symbol)
            .font(.caption)
            .lineLimit(1)
            .padding(.horizontal, 8).padding(.vertical, 3)
            .background(Color.accentColor.opacity(0.12), in: .capsule)
            .foregroundStyle(.tint)
    }
}

struct ErrorBanner: View {
    let message: String
    var retry: (() -> Void)?

    var body: some View {
        ContentUnavailableView {
            Label("Could not load", systemImage: "wifi.exclamationmark")
        } description: {
            Text(message)
        } actions: {
            if let retry { Button("Try again", action: retry).buttonStyle(.borderedProminent) }
        }
    }
}

extension SessionStore {
    /// Runs an API call; a 401 signs the user out, other errors are returned as a message.
    func call<T>(_ work: (APIClient) async throws -> T) async -> Result<T, Error> {
        do {
            return .success(try await work(api))
        } catch APIError.unauthorized {
            sessionExpired()
            return .failure(APIError.unauthorized("Your session has ended."))
        } catch {
            return .failure(error)
        }
    }
}
