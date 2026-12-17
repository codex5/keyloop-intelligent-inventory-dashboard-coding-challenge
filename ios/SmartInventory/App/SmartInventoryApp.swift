import SwiftUI

@main
struct SmartInventoryApp: App {
    @State private var session = SessionStore()

    var body: some Scene {
        WindowGroup {
            RootView()
                .environment(session)
        }
    }
}

struct RootView: View {
    @Environment(SessionStore.self) private var session

    var body: some View {
        Group {
            if session.isRestoring {
                ProgressView("Signing in…")
            } else if session.isSignedIn {
                MainTabView()
            } else {
                LoginView()
            }
        }
        .task { await session.restore() }
        .animation(.default, value: session.isSignedIn)
    }
}

enum AppTab: Hashable { case overview, vehicles, aging, account }

struct MainTabView: View {
    @State private var tab: AppTab = .overview

    var body: some View {
        TabView(selection: $tab) {
            Tab("Overview", systemImage: "chart.bar.xaxis", value: AppTab.overview) {
                OverviewView(openAging: { tab = .aging })
            }
            Tab("Vehicles", systemImage: "car.2", value: AppTab.vehicles) {
                VehicleListView(mode: .all)
            }
            Tab("Aging stock", systemImage: "clock.badge.exclamationmark", value: AppTab.aging) {
                VehicleListView(mode: .aging)
            }
            Tab("Account", systemImage: "person.crop.circle", value: AppTab.account) {
                AccountView()
            }
        }
    }
}
